<?php
declare(strict_types=1);

namespace LibreriePersonali\Scheduler;

/** Messaggi mostrabili (it/en). Gli host possono sostituirli passando un traduttore al Target. */
final class Messages
{
    private const TEXT = [
        'invalid' => ['Pianificazione non valida.', 'Invalid schedule.'],
        'saved_cron' => ['Crontab aggiornato.', 'Crontab updated.'],
        'saved_windows' => ['Pianificazione di Windows salvata.', 'Windows schedule saved.'],
        'cron_unavailable' => ['Crontab non disponibile su questo server.', 'Crontab is not available on this server.'],
        'cron_rejected' => ['Il crontab è stato rifiutato dal sistema.', 'The crontab was rejected by the system.'],
        'external_conflict' => ['Il job è già pianificato fuori dal blocco gestito.', 'The job is already scheduled outside the managed block.'],
        'windows_unavailable' => ['Utilità di pianificazione di Windows non accessibile.', 'Windows Task Scheduler is not accessible.'],
        'job_disabled' => ['L\'attività Windows è disattivata.', 'The Windows task is disabled.'],
        'unknown_job' => ['Job sconosciuto.', 'Unknown job.'],
        'every_minute' => ['Ogni minuto', 'Every minute'],
        'every_minutes' => ['Ogni {minutes} minuti', 'Every {minutes} minutes'],
        'daily_at' => ['Ogni giorno alle {time}', 'Every day at {time}'],
        'weekly_at' => ['Ogni lunedì alle {time}', 'Every Monday at {time}'],
        'custom' => ['Personalizzata', 'Custom'],
        'not_registered' => ['Non registrata', 'Not registered'],
    ];

    public static function text(string $key, string $locale = 'it', array $params = []): string
    {
        $row = self::TEXT[$key] ?? [$key, $key];
        return strtr($row[$locale === 'en' ? 1 : 0], $params);
    }
}
