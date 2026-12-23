<?php
declare(strict_types=1);

namespace LibreriePersonali\Scheduler;

use Closure;
use RuntimeException;

/** Gestione del crontab dell'utente corrente: un blocco "BEGIN/END <name> (managed)" per Target. */
final class CronDriver
{
    private const CRONTAB = '/usr/bin/crontab';
    private ?Closure $runner;

    /** @var array<string,Job> */
    private array $jobs;

    /** @param ?callable(list<string>,string):array{0:int,1:string} $runner [codice, output] per i test */
    public function __construct(private readonly Target $t, ?callable $runner = null, private readonly ?bool $available = null)
    {
        $this->jobs = $t->jobsFor('cron');
        $this->runner = $runner === null ? null : Closure::fromCallable($runner);
    }

    public function available(): bool
    {
        return $this->available ?? (in_array(PHP_OS_FAMILY, ['Linux', 'Darwin', 'BSD'], true) && is_executable(self::CRONTAB) && function_exists('proc_open'));
    }

    public function verifyCommand(): string
    {
        return 'crontab -l | grep ' . $this->t->cronMarker;
    }

    public function installCommand(): string
    {
        return '';
    }

    public function view(?array $only = null): array
    {
        if (!$this->available()) return ['available' => false, 'error' => $this->t->text('cron_unavailable'), 'jobs' => [], 'missing' => false];
        try {
            [$other, $installed] = $this->split($this->read());
            $external = $this->externalJobs($other);
        } catch (RuntimeException $e) {
            return ['available' => false, 'error' => $e->getMessage(), 'jobs' => [], 'missing' => false];
        }
        $jobs = [];
        foreach ($this->jobs as $id => $job) {
            if ($only !== null && !in_array($id, $only, true)) continue;
            $labels = array_values(array_unique(array_merge(isset($installed[$id]) ? [$installed[$id]] : [], $external[$id] ?? [])));
            $jobs[] = [
                'id' => $id, 'label' => $job->label, 'description' => $job->description,
                'enabled' => isset($installed[$id]) || isset($external[$id]), 'registered' => true,
                'external_only' => isset($external[$id]) && !isset($installed[$id]),
                'schedule_labels' => array_map(fn(string $e): array => ['label' => $this->describe($e)], $labels),
                'expression' => $installed[$id] ?? (array_values($external[$id] ?? [])[0] ?? $job->defaultCron),
                'external_schedules' => implode(', ', $external[$id] ?? []),
                'can_override' => !isset($installed[$id]) && $this->overrideExpression($external[$id] ?? []) !== null,
                'command' => $this->commandLine($job),
            ];
        }
        return ['available' => true, 'error' => '', 'jobs' => $jobs, 'missing' => false];
    }

    public function others(): array
    {
        if (!$this->available()) return [];
        try {
            [$other] = $this->split($this->read());
        } catch (RuntimeException) {
            return [];
        }
        $rows = [];
        foreach (explode("\n", $other) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') continue;
            if (preg_match('~^((?:\S+\h+){4}\S+|@\w+)\h+(.+)$~', $line, $m)) $rows[] = ['schedule' => $m[1], 'command' => $m[2]];
        }
        return $rows;
    }

    public function describe(string $expression): string
    {
        $n = preg_replace('/\h+/', ' ', $expression) ?? $expression;
        if ($n === '* * * * *' || $n === '*/1 * * * *') return $this->t->text('every_minute');
        if (preg_match('~^\*/([0-9]+) \* \* \* \*$~D', $n, $m)) return $this->t->text('every_minutes', ['{minutes}' => $m[1]]);
        if (preg_match('~^(\d{1,2}) \* \* \* \*$~D', $n)) return $this->t->text('every_minutes', ['{minutes}' => '60']);
        if (preg_match('~^(\d{1,2}) (\d{1,2}) \* \* \*$~D', $n, $m)) return $this->t->text('daily_at', ['{time}' => sprintf('%02d:%02d', $m[2], $m[1])]);
        return $expression;
    }

    public function save(array $input, ?array $only = null): string
    {
        if (!$this->available()) throw new SchedulerException($this->t->text('cron_unavailable'));
        $root = $this->t->root;
        if (!preg_match('~^(?:[A-Za-z]:)?/[a-zA-Z0-9._/-]+$~D', $root)) throw new SchedulerException($this->t->text('invalid'));
        $enabled = $input['enabled'] ?? [];
        $expressions = $input['expressions'] ?? [];
        $override = $input['override_job'] ?? null;
        if ($override !== null && (!is_string($override) || !isset($this->jobs[$override]))) throw new SchedulerException($this->t->text('invalid'));
        if (!is_array($enabled) || !is_array($expressions) || array_diff_key($enabled, $this->jobs)) throw new SchedulerException($this->t->text('invalid'));
        $jobs = [];
        foreach (array_keys($this->jobs) as $id) {
            if ($override !== null) break;
            if ($only !== null && !in_array($id, $only, true)) continue;
            if (($enabled[$id] ?? null) !== '1') continue;
            $expression = $expressions[$id] ?? null;
            if (!is_string($expression) || strlen($expression) > 100
                || !preg_match('~^\h*([0-9*,/-]+(?:\h+[0-9*,/-]+){4})\h*$~D', $expression, $match)) {
                throw new SchedulerException($this->t->text('invalid'));
            }
            $jobs[$id] = preg_replace('/\h+/', ' ', $match[1]);
        }
        foreach (['lock', 'log'] as $name) {
            $dir = "$root/var/$name";
            if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) throw new RuntimeException('Cannot create runtime directory');
        }
        $lock = @fopen("$root/var/lock/cron-editor-{$this->t->cronMarker}.lock", 'c');
        if ($lock === false) throw new RuntimeException('Cannot open crontab editor lock');
        try {
            if (!flock($lock, LOCK_EX)) throw new RuntimeException('Cannot lock crontab editor');
            [$other, $installed] = $this->split($this->read());
            $external = $this->externalJobs($other);
            if ($only !== null) {
                foreach ($installed as $id => $expression) {
                    if (!in_array($id, $only, true)) $jobs[$id] = $expression;
                }
            }
            if ($override !== null) {
                $entries = $external[$override] ?? [];
                $expression = $this->overrideExpression($entries);
                if ($expression === null || isset($installed[$override])) throw new SchedulerException($this->t->text('invalid'));
                $lines = explode("\n", $other);
                $index = array_key_first($entries);
                $lines[$index] = '# ' . $lines[$index];
                $other = implode("\n", $lines);
                $jobs = $installed + [$override => $expression];
            } elseif (array_intersect_key($jobs, $external)) {
                throw new SchedulerException($this->t->text('external_conflict'));
            }
            $lines = [];
            foreach (array_keys($this->jobs) as $id) {
                if (isset($jobs[$id])) $lines[] = $jobs[$id] . ' ' . $this->commandLine($this->jobs[$id]);
            }
            $updated = $other;
            if ($lines) {
                $updated = rtrim($other, "\n") . "\n" . $this->t->beginMarker() . "\n" . implode("\n", $lines) . "\n" . $this->t->endMarker() . "\n";
            }
            [$code, $output] = $this->run(['-'], $updated);
            if ($code !== 0) {
                $err = trim($output);
                throw new SchedulerException($this->t->text('cron_rejected') . ($err !== '' ? ': ' . $err : ''));
            }
            [$readOther, $readInstalled] = $this->split($this->read());
            if ($readInstalled != $jobs) {
                throw new SchedulerException($this->t->text('cron_rejected'));
            }
        } finally {
            fclose($lock);
        }
        return $this->t->text('saved_cron');
    }

    /** @return ?int codice di uscita se $wait, altrimenti null (avvio in background) */
    public function start(string $id, bool $wait = false): ?int
    {
        if (!isset($this->jobs[$id])) throw new SchedulerException($this->t->text('unknown_job'));
        $job = $this->jobs[$id];
        $cmd = ($job->runner === 'php' ? $this->t->php . ' ' : '') . escapeshellarg($this->t->root . '/' . $job->script) . ($job->arguments !== '' ? ' ' . $job->arguments : '') . ($job->runner === 'php' ? ' --manual' : '');
        $env = $this->t->env + getenv();
        if ($wait) {
            $process = @proc_open($cmd, [['file', '/dev/null', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes, $this->t->root, $env);
            if (!is_resource($process)) throw new RuntimeException('Cannot start job');
            stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            return proc_close($process);
        }
        $process = @proc_open('nohup ' . $cmd . ' >/dev/null 2>&1 &', [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, $this->t->root, $env);
        if (!is_resource($process)) throw new RuntimeException('Cannot start job');
        foreach ($pipes as $pipe) fclose($pipe);
        return null;
    }

    public function commandLine(Job $job): string
    {
        $env = '';
        foreach ($this->t->env as $key => $value) $env .= "$key=$value ";
        $log = $job->log === 'null' ? '/dev/null' : $this->t->root . '/' . ($job->log !== '' ? $job->log : 'var/log/' . $job->id . '.log');
        return $env . $this->invocation($job) . ($job->log === 'null' ? ' >' : ' >> ') . $log . ' 2>&1 # ' . $this->t->cronMarker . ':' . $job->id;
    }

    private function invocation(Job $job): string
    {
        return ($job->runner === 'php' ? $this->t->php . ' ' : '') . $this->t->root . '/' . $job->script . ($job->arguments !== '' ? ' ' . $job->arguments : '');
    }

    private function externalJobs(string $text): array
    {
        $jobs = [];
        $root = preg_quote($this->t->root, '~');
        foreach (explode("\n", $text) as $index => $line) {
            if (str_starts_with(ltrim($line), '#')
                || !preg_match('~^\h*((?:\S+\h+){4}\S+|@\w+)\h+([^#]+)~', $line, $entry)) continue;
            foreach ($this->jobs as $id => $job) {
                $script = preg_quote($job->script, '~');
                $args = $job->arguments !== '' ? '["\']?\\h+' . preg_quote($job->arguments, '~') : '';
                if (preg_match("~(?:^|\\h)(?:(?:\\S*/)?(?:php|bash|sh)\\h+)?[\"']?$root/$script$args(?=[\"'\\s>]|$)~", trim($entry[2]))) {
                    $jobs[$id][$index] = $entry[1];
                }
            }
        }
        return $jobs;
    }

    private function overrideExpression(array $entries): ?string
    {
        if (count($entries) !== 1) return null;
        $expression = reset($entries);
        return preg_match('~^[0-9*,/-]+(?:\h+[0-9*,/-]+){4}$~D', $expression) ? preg_replace('/\h+/', ' ', $expression) : null;
    }

    private function read(): string
    {
        [$code, $output] = $this->run(['-l']);
        if ($code === 0) return $output;
        if ($code === 1 && str_contains($output, 'no crontab for ')) return '';
        throw new RuntimeException('Cannot read crontab');
    }

    /** @return array{0:string,1:array<string,string>} [testo fuori dal blocco, id => espressione] */
    private function split(string $text): array
    {
        $b = $this->t->beginMarker();
        $e = $this->t->endMarker();
        if (!str_contains($text, $b) && !str_contains($text, $e)) return [$text, []];
        $begin = preg_quote($b, '~');
        $end = preg_quote($e, '~');
        if (substr_count($text, $b) !== 1 || substr_count($text, $e) !== 1
            || !preg_match("~^$begin\n(.*?)^$end(?:\n|$)~ms", $text, $match, PREG_OFFSET_CAPTURE)) {
            throw new RuntimeException('Malformed crontab block for ' . $this->t->name);
        }
        $jobs = [];
        $marker = preg_quote($this->t->cronMarker, '~');
        foreach (explode("\n", $match[1][0]) as $line) {
            if ($line === '') continue;
            if (!preg_match("~^([0-9*,/-]+(?: [0-9*,/-]+){4}) .+ # $marker:([a-z0-9_-]+)\$~D", $line, $job)
                || !isset($this->jobs[$job[2]]) || isset($jobs[$job[2]])) {
                throw new RuntimeException('Unexpected entry in crontab block for ' . $this->t->name);
            }
            $jobs[$job[2]] = $job[1];
        }
        [$block, $offset] = $match[0];
        return [substr_replace($text, '', $offset, strlen($block)), $jobs];
    }

    /** @return array{0:int,1:string} */
    private function run(array $arguments, string $input = ''): array
    {
        if ($this->runner !== null) return ($this->runner)($arguments, $input);
        $process = @proc_open([self::CRONTAB, ...$arguments], [['pipe', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes, null, array_replace(getenv(), ['LC_ALL' => 'C']));
        if (!is_resource($process)) throw new RuntimeException('Cannot run crontab');
        $written = $input === '' ? 0 : fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $code = proc_close($process);
        if ($written !== strlen($input) || $output === false) throw new RuntimeException('Crontab I/O failed');
        return [$code, $output];
    }
}
