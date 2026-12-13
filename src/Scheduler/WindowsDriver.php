<?php
declare(strict_types=1);

namespace LibreriePersonali\Scheduler;

use Closure;
use RuntimeException;
use Throwable;

/** Gestione delle attivita' "<prefisso><job>" in Utilita' di pianificazione di Windows tramite resources/scheduler.ps1. */
final class WindowsDriver
{
    private ?Closure $runner;

    /** @param ?callable(list<string>):string $runner argomenti PowerShell -> output (per i test) */
    /** @var array<string,Job> */
    private array $jobs;

    public function __construct(private readonly Target $t, ?callable $runner = null, private readonly ?string $script = null)
    {
        $this->jobs = $t->jobsFor('windows');
        $this->runner = $runner === null ? null : Closure::fromCallable($runner);
    }

    private function config(): string
    {
        $jobs = [];
        foreach ($this->jobs as $job) {
            [$frequency, $time] = $job->windowsDefault();
            $jobs[] = ['id' => $job->id, 'script' => $job->script, 'arguments' => $job->arguments, 'frequency' => $frequency, 'time' => $time];
        }
        return base64_encode((string)json_encode(['prefix' => $this->t->windowsPrefix, 'root' => $this->t->root, 'jobs' => $jobs], JSON_UNESCAPED_SLASHES));
    }

    public function verifyCommand(): string
    {
        return 'schtasks.exe /Query /FO TABLE | findstr /I "' . $this->t->windowsPrefix . '"';
    }

    public function installCommand(): string
    {
        return 'powershell.exe -ExecutionPolicy RemoteSigned -File "' . (realpath($this->script ?? dirname(__DIR__, 2) . '/resources/scheduler.ps1') ?: 'resources/scheduler.ps1') . '" -Mode Install -Config ' . $this->config();
    }

    public function view(?array $only = null): array
    {
        try {
            $rows = json_decode($this->run(['-Mode', 'List']), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return ['available' => false, 'error' => $this->t->text('windows_unavailable'), 'jobs' => [], 'missing' => false];
        }
        $byId = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (isset($row['id'])) $byId[$row['id']] = $row;
        }
        $jobs = [];
        $missing = false;
        foreach ($this->jobs as $id => $job) {
            if ($only !== null && !in_array($id, $only, true)) continue;
            $row = $byId[$id] ?? null;
            $time = $row['time'] ?? null;
            $interval = (string)($row['interval'] ?? '');
            $registered = $row !== null;
            $missing = $missing || !$registered;
            [, $defaultTime] = $job->windowsDefault();
            $weekly = $registered && !empty($row['weekly']);
            if (!$registered) {
                $current = $this->t->text('not_registered');
            } elseif ($weekly) {
                $current = $this->t->text('weekly_at', ['{time}' => (string)$time]);
            } elseif ($time) {
                $current = $this->t->text('daily_at', ['{time}' => $time]);
            } else {
                $current = in_array($interval, Scheduler::MINUTES, true) ? $this->interval($interval) : $this->t->text('custom');
            }
            $jobs[] = [
                'id' => $id, 'label' => $job->label, 'description' => $job->description, 'registered' => $registered,
                'enabled' => $registered && (bool)$row['enabled'], 'current' => $current,
                'time' => $time ?? ($defaultTime === '00:00' ? '03:23' : $defaultTime), 'next_run' => $row['next_run'] ?? '',
                'intervals' => array_map(fn(string $m): array => ['value' => $m, 'label' => $this->interval($m)], Scheduler::MINUTES),
                'command' => 'schtasks.exe /Query /TN "' . $this->t->windowsPrefix . $id . '" /FO LIST /V',
            ];
        }
        return ['available' => true, 'error' => '', 'jobs' => $jobs, 'missing' => $missing];
    }

    public function save(array $input, ?array $only = null): string
    {
        $id = $input['job'] ?? null;
        $schedule = $input['schedule'] ?? 'keep';
        $time = $input['at'] ?? '03:23';
        if (!is_string($id) || !isset($this->jobs[$id])
            || !in_array($schedule, ['keep', 'daily', 'weekly', ...Scheduler::MINUTES], true)
            || (in_array($schedule, ['daily', 'weekly'], true) && (!is_string($time) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time)))) {
            throw new SchedulerException($this->t->text('invalid'));
        }
        $enabled = ($input['enabled'] ?? '') === '1';
        $args = ['-Mode', 'Update', '-Job', $id, '-Enabled', $enabled ? '1' : '0', '-Schedule', $schedule];
        if (in_array($schedule, ['daily', 'weekly'], true)) $args = [...$args, '-At', $time];
        try {
            $this->run($args);
        } catch (RuntimeException) {
            throw new SchedulerException($this->t->text('windows_unavailable'));
        }
        return $this->t->text('saved_windows');
    }

    public function start(string $id, bool $wait = false): ?int
    {
        if (!isset($this->jobs[$id])) throw new SchedulerException($this->t->text('unknown_job'));
        try {
            $this->run(['-Mode', 'Start', '-Job', $id]);
        } catch (RuntimeException $e) {
            if (str_contains($e->getMessage(), '0x80041326')) throw new SchedulerException($this->t->text('job_disabled'), 0, $e);
            throw $e;
        }
        return null;
    }

    /** Attivita' pianificate non gestite da questo Target (sola lettura). */
    public function others(): array
    {
        try {
            $rows = json_decode($this->run(['-Mode', 'Others']), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return [];
        }
        return is_array($rows) ? $rows : [];
    }

    private function interval(string $minutes): string
    {
        return $minutes === '1' ? $this->t->text('every_minute') : $this->t->text('every_minutes', ['{minutes}' => $minutes]);
    }

    private function run(array $arguments): string
    {
        $arguments = [...$arguments, '-Config', $this->config()];
        if ($this->runner !== null) return ($this->runner)($arguments);
        $exe = (getenv('SystemRoot') ?: 'C:\\Windows') . '\\System32\\WindowsPowerShell\\v1.0\\powershell.exe';
        $script = $this->script ?? dirname(__DIR__, 2) . '/resources/scheduler.ps1';
        if (PHP_OS_FAMILY !== 'Windows' || !function_exists('proc_open') || !is_file($exe) || !is_file($script)) {
            throw new RuntimeException('Windows Task Scheduler helper is unavailable');
        }
        $process = @proc_open([$exe, '-NoLogo', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'RemoteSigned', '-File', $script, ...$arguments],
            [['pipe', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes);
        if (!is_resource($process)) throw new RuntimeException('Cannot start Windows Task Scheduler helper');
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $code = proc_close($process);
        if ($code !== 0 || $output === false) {
            $detail = $output === false ? '' : preg_replace('/[\x00-\x1F\x7F]+/', ' ', trim(mb_scrub($output, 'UTF-8'))) ?? '';
            throw new RuntimeException('Windows Task Scheduler helper failed (' . $code . ') ' . mb_substr($detail, 0, 600));
        }
        return $output;
    }
}
