<?php

namespace DirectoryTree\ImapEngine\Enums;

enum ImapSearchKey: string
{
    case Cc = 'CC';
    case On = 'ON';
    case To = 'TO';
    case All = 'ALL';
    case New = 'NEW';
    case Old = 'OLD';
    case Bcc = 'BCC';
    case Uid = 'UID';
    case Seen = 'SEEN';
    case Body = 'BODY';
    case From = 'FROM';
    case Text = 'TEXT';
    case Draft = 'DRAFT';
    case Since = 'SINCE';
    case SentOn = 'SENTON';
    case SentSince = 'SENTSINCE';
    case SentBefore = 'SENTBEFORE';
    case Recent = 'RECENT';
    case Unseen = 'UNSEEN';
    case Before = 'BEFORE';
    case Header = 'HEADER';
    case Larger = 'LARGER';
    case Deleted = 'DELETED';
    case Flagged = 'FLAGGED';
    case Keyword = 'KEYWORD';
    case Unkeyword = 'UNKEYWORD';
    case Subject = 'SUBJECT';
    case Smaller = 'SMALLER';
    case Answered = 'ANSWERED';
    case Undeleted = 'UNDELETED';
    case Unflagged = 'UNFLAGGED';
    case Unanswered = 'UNANSWERED';

    /**
     * Determine if the key performs a text search.
     */
    public function isTextSearch(): bool
    {
        return in_array($this, [
            self::Cc,
            self::To,
            self::Bcc,
            self::Body,
            self::From,
            self::Text,
            self::Header,
            self::Subject,
        ], true);
    }
}
