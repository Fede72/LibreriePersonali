<?php
declare(strict_types=1);

namespace LibreriePersonali\Scheduler;

use Closure;

/**
 * Un progetto pianificabile sulla macchina locale: radice, job, prefisso attivita' Windows, marcatore crontab.
 * Piu' Target (Monitor, Agent, Falesia, ...) possono convivere nello stesso crontab, ognuno nel suo blocco.
 */
final class Target
{
    /** @var array<string,Job> */
    public readonly array $jobs;
    private ?Closure $translator;
    public readonly string $root;

    /**
     * @param list<Job> $jobs
     * @param array<string,string> $env variabili d'ambiente scritte davanti al comando cron (es. LM_ENV)
     * @param ?callable(string,array):?string $translator chiave messaggio + parametri -> testo (null = predefinito)
     */
    public function __construct(
        public readonly string $name,
        string $root,
        array $jobs,
        public readonly string $windowsPrefix,
        public readonly string $cronMarker,
        public readonly array $env = [],
        public readonly string $php = '/usr/bin/php',
        public readonly string $locale = 'it',
        ?callable $translator = null,
        public readonly string $title = '',
    ) {
        $byId = [];
        foreach ($jobs as $job) {
            $byId[$job->id] = $job;
        }
        $this->jobs = $byId;
        $this->root = rtrim(str_replace('\\', '/', $root), '/');
        $this->translator = $translator === null ? null : Closure::fromCallable($translator);
        if (!preg_match('/^[A-Za-z0-9 _.-]+$/D', $name) || !preg_match('/^[A-Za-z0-9_-]+-$/D', $windowsPrefix)
            || !preg_match('/^[a-z0-9-]+$/D', $cronMarker)) {
            throw new SchedulerException('Invalid target definition');
        }
        foreach ($env as $key => $value) {
            if (!preg_match('/^[A-Z][A-Z0-9_]*$/D', (string)$key) || !preg_match('~^[A-Za-z0-9._/:-]*$~D', (string)$value)) {
                throw new SchedulerException('Invalid target environment');
            }
        }
    }

    /** Job applicabili a un driver: 'cron' (Linux) o 'windows' (solo script PHP). @return array<string,Job> */
    public function jobsFor(string $driver): array
    {
        return array_filter($this->jobs, static fn (Job $j): bool => $driver === 'cron'
            ? $j->platform !== 'windows'
            : $j->platform !== 'linux' && $j->runner === 'php');
    }

    public function text(string $key, array $params = []): string
    {
        return ($this->translator !== null ? ($this->translator)($key, $params) : null) ?? Messages::text($key, $this->locale, $params);
    }

    public function beginMarker(): string
    {
        return '# BEGIN ' . $this->name . ' (managed)';
    }

    public function endMarker(): string
    {
        return '# END ' . $this->name . ' (managed)';
    }

    public function label(): string
    {
        return $this->title !== '' ? $this->title : $this->name;
    }
}
