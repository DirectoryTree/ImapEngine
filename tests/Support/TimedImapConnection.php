<?php

namespace Tests\Support;

use Carbon\Carbon;
use DirectoryTree\Imap\Connection\IdleSession;
use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Connection\TaggedCommand;

class TimedImapConnection extends ImapConnection
{
    /**
     * Run IDLE against the test clock so watch intervals can elapse without sleeping.
     */
    protected function newIdleSession(TaggedCommand $command): IdleSession
    {
        $done = fn () => $this->write('DONE', $command->redaction);

        return new class($command, $this, $this->stream, $this->read(...), $done) extends IdleSession
        {
            protected function now(): float
            {
                return Carbon::now()->getTimestamp();
            }
        };
    }
}
