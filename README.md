# LibreriePersonali

Librerie PHP condivise dai progetti Falesia (Monitor, Agent, Falesia).

## Scheduler (`LibreriePersonali\Scheduler`)

Legge e gestisce le pianificazioni dell'host: **crontab** (Linux, un blocco `# BEGIN <nome> (managed)` per progetto)
o **Utilita' di pianificazione** di Windows (attivita' `<prefisso><job>`, tramite `resources/scheduler.ps1`).

```php
use LibreriePersonali\Scheduler\{Job, Scheduler, Target};

$target = new Target(
    name: 'Little Monitor', root: '/var/www/monitor', windowsPrefix: 'LittleMonitor-', cronMarker: 'lm-job',
    jobs: [new Job('purge', 'Pulizia', 'bin/purge.php', '23 3 * * *', 'Descrizione')],
    env: ['LM_ENV' => 'production'],
);
$scheduler = Scheduler::for($target);
$view = $scheduler->view();                 // jobs, available, missing, verify_command, install_command
$scheduler->save($_POST);                   // cron: enabled[id], expressions[id]; Windows: job, enabled, schedule, at
$scheduler->start('purge');                 // esegue subito
$scheduler->others();                       // voci non gestite (sola lettura)
```

Piu' `Target` convivono nello stesso crontab (blocchi separati). I messaggi sono it/en (`Target::$locale`)
o personalizzabili con un traduttore. Nessuna dipendenza esterna.

## Uso con Composer (repository locale)

```json
"repositories": [{"type": "path", "url": "../LibreriePersonali", "options": {"symlink": false}}],
"require": {"fede72/librerie-personali": "@dev"}
```

Test: `phpunit -c phpunit.xml.dist`.
