<?php

namespace Tests\Support;

use Carbon\Carbon;
use DirectoryTree\Imap\Connection\IdleSession;
use DirectoryTree\Imap\Connection\ImapCommand;
use DirectoryTree\Imap\Connection\ImapConnection;

class TimedImapConnection extends ImapConnection
{
    /**
     * Run IDLE against the test clock so watch intervals can elapse without sleeping.
     */
    protected function newIdleSession(ImapCommand $command): IdleSession
    {
        return new class($command, $this) extends IdleSession
        {
            protected function now(): float
            {
                return Carbon::now()->getTimestamp();
            }
        };
    }
}
