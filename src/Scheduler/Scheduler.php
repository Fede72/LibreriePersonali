<?php
declare(strict_types=1);

namespace LibreriePersonali\Scheduler;

/** Punto d'ingresso: sceglie il driver giusto per il sistema operativo e unifica la vista per i template. */
final class Scheduler
{
    public const MINUTES = ['1', '5', '15', '30', '60'];

    public function __construct(private readonly Target $target, private readonly CronDriver|WindowsDriver|null $driver = null)
    {
    }

    public static function for(Target $target): self
    {
        return new self($target);
    }

    private function driver(): CronDriver|WindowsDriver
    {
        return $this->driver ?? (PHP_OS_FAMILY === 'Windows' ? new WindowsDriver($this->target) : new CronDriver($this->target));
    }

    public function target(): Target
    {
        return $this->target;
    }

    public function isWindows(): bool
    {
        return $this->driver() instanceof WindowsDriver;
    }

    /**
     * Vista unificata: ['driver','available','error','jobs'=>[...],'missing','verify_command','install_command'].
     * @param ?list<string> $only limita i job mostrati (gli altri restano invariati al salvataggio)
     */
    public function view(?array $only = null): array
    {
        $driver = $this->driver();
        $view = $driver->view($only);
        $view['driver'] = $driver instanceof WindowsDriver ? 'windows' : 'cron';
        $view['verify_command'] = $driver->verifyCommand();
        $view['install_command'] = $driver->installCommand();
        return $view;
    }

    /** Salva: Windows = un job per volta ($input['job']); cron = tutto il blocco gestito. */
    public function save(array $input, ?array $only = null): string
    {
        return $this->driver()->save($input, $only);
    }

    /** Avvia subito un job (Windows: attivita' pianificata; cron: processo PHP in background). */
    public function start(string $id, bool $wait = false): ?int
    {
        return $this->driver()->start($id, $wait);
    }

    /** Righe del crontab / attivita' non gestite da questo Target (sola lettura). */
    public function others(): array
    {
        return $this->driver()->others();
    }
}
