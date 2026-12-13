<?php
declare(strict_types=1);

namespace LibreriePersonali\Scheduler;

/** Un job pianificabile: script PHP relativo alla radice del progetto + pianificazione predefinita (formato cron). */
final class Job
{
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly string $script,
        public readonly string $defaultCron = '0 3 * * *',
        public readonly string $description = '',
        /** Argomenti aggiuntivi dopo lo script (solo caratteri sicuri). */
        public readonly string $arguments = '',
        /** 'php' = eseguito con l'interprete PHP; 'exec' = script eseguibile (es. .sh) lanciato direttamente. */
        public readonly string $runner = 'php',
        /** File di log relativo alla radice ('' = var/log/<id>.log; 'null' = /dev/null). */
        public readonly string $log = '',
        /** 'all' | 'linux' | 'windows': dove il job ha senso. */
        public readonly string $platform = 'all',
    ) {
        if (!in_array($runner, ['php', 'exec'], true) || !in_array($platform, ['all', 'linux', 'windows'], true)
            || ($log !== '' && $log !== 'null' && (!preg_match('~^[A-Za-z0-9._/-]+$~D', $log) || str_contains($log, '..')))) {
            throw new SchedulerException('Invalid job definition: ' . $id);
        }
        if (!preg_match('/^[a-z0-9][a-z0-9_-]*$/D', $id)) {
            throw new SchedulerException('Invalid job id: ' . $id);
        }
        if (!preg_match('~^[A-Za-z0-9._/-]+$~D', $script) || str_contains($script, '..')) {
            throw new SchedulerException('Invalid job script: ' . $script);
        }
        if ($arguments !== '' && !preg_match('~^[A-Za-z0-9._=/ :-]+$~D', $arguments)) {
            throw new SchedulerException('Invalid job arguments');
        }
    }

    /** @return array{0:string,1:string} [frequenza ('1','5',...,'daily'), 'HH:MM'] equivalente per Windows */
    public function windowsDefault(): array
    {
        $cron = preg_replace('/\h+/', ' ', trim($this->defaultCron)) ?? '';
        if ($cron === '* * * * *') return ['1', '00:00'];
        if (preg_match('~^\*/(\d+) \* \* \* \*$~D', $cron, $m)) {
            foreach (Scheduler::MINUTES as $minutes) {
                if ((int)$minutes >= (int)$m[1]) return [$minutes, '00:00'];
            }
            return ['60', '00:00'];
        }
        if (preg_match('~^\d{1,2} \* \* \* \*$~D', $cron)) return ['60', '00:00'];
        if (preg_match('~^(\d{1,2}) (\d{1,2}) \* \* \*$~D', $cron, $m)) return ['daily', sprintf('%02d:%02d', $m[2], $m[1])];
        if (preg_match('~^(\d{1,2}) (\d{1,2}) \* \* [0-7]$~D', $cron, $m)) return ['weekly', sprintf('%02d:%02d', $m[2], $m[1])];
        return ['daily', '03:00'];
    }
}
