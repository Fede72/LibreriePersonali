<?php
declare(strict_types=1);

namespace LibreriePersonali\Scheduler;

use RuntimeException;

/** Errore di gestione pianificazione; il messaggio e' gia' localizzato e mostrabile all'amministratore. */
class SchedulerException extends RuntimeException
{
}
