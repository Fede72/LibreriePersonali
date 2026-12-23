<?php
declare(strict_types=1);

namespace LibreriePersonali\Scheduler;

/**
 * Manifest `scheduler.json` nella radice di un progetto: descrive i suoi job cosi' che un altro progetto
 * sulla stessa macchina (es. il pannello di Falesia) possa gestirli senza conoscerne il codice.
 * La radice NON e' nel manifest: la fornisce chi lo carica (nessun percorso assoluto nel codice).
 */
final class Manifest
{
    public const FILE = 'scheduler.json';

    public static function toArray(Target $t): array
    {
        $jobs = [];
        foreach ($t->jobs as $j) {
            $jobs[] = array_filter([
                'id' => $j->id, 'label' => $j->label, 'script' => $j->script, 'cron' => $j->defaultCron,
                'description' => $j->description, 'arguments' => $j->arguments,
                'runner' => $j->runner === 'php' ? '' : $j->runner, 'log' => $j->log,
                'platform' => $j->platform === 'all' ? '' : $j->platform,
            ], static fn (string $v): bool => $v !== '');
        }
        return ['name' => $t->name, 'title' => $t->title, 'windowsPrefix' => $t->windowsPrefix, 'cronMarker' => $t->cronMarker,
            'php' => $t->php, 'jobs' => $jobs];
    }

    public static function fromArray(array $m, string $root, string $locale = 'it', ?array $env = null, ?callable $translator = null): Target
    {
        $jobs = [];
        foreach ((array)($m['jobs'] ?? []) as $j) {
            $jobs[] = new Job((string)($j['id'] ?? ''), (string)($j['label'] ?? $j['id'] ?? ''), (string)($j['script'] ?? ''),
                (string)($j['cron'] ?? '0 3 * * *'), (string)($j['description'] ?? ''), (string)($j['arguments'] ?? ''),
                (string)($j['runner'] ?? 'php'), (string)($j['log'] ?? ''), (string)($j['platform'] ?? 'all'));
        }
        if ($jobs === []) throw new SchedulerException('Manifest without jobs');
        return new Target((string)($m['name'] ?? ''), $root, $jobs, (string)($m['windowsPrefix'] ?? ''), (string)($m['cronMarker'] ?? ''),
            $env ?? (array)($m['env'] ?? []), (string)($m['php'] ?? '/usr/bin/php'), $locale, $translator, (string)($m['title'] ?? ''));
    }

    /** Carica `<root>/scheduler.json`; null se assente. */
    public static function load(string $root, string $locale = 'it', ?array $env = null): ?Target
    {
        $file = rtrim($root, '/\\') . '/' . self::FILE;
        if (!is_file($file)) return null;
        $data = json_decode((string)file_get_contents($file), true);
        return is_array($data) ? self::fromArray($data, $root, $locale, $env) : null;
    }

    public static function write(Target $t, string $root): void
    {
        $dir = rtrim($root, '/\\');
        $file = $dir . '/' . self::FILE;
        $tmp = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $json = json_encode(self::toArray($t), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        if (file_put_contents($tmp, $json, LOCK_EX) === false) {
            throw new SchedulerException('Cannot write manifest file: ' . $tmp);
        }
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            throw new SchedulerException('Cannot update manifest file: ' . $file);
        }
    }
}
