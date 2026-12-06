<?php
declare(strict_types=1);

namespace AstrX\Chat;

/**
 * Who a room message is for (chat_message.audience): everyone in the room,
 * members only ([M]) or staff only ([S]). A reader never gets a message
 * above their own level, and nobody can write to an audience they are not
 * in. The send box offers them as "To: Members only" and "To: Staff only",
 * the API as `audience`.
 */
final class ChatAudience
{
    public const int EVERYONE = 0;
    public const int MEMBERS  = 1;
    public const int STAFF    = 2;

    /** The send box's values for the two restricted audiences. */
    public const string TO_MEMBERS = '@members';
    public const string TO_STAFF   = '@staff';

    /** The highest audience someone reads and writes to. */
    public static function capOf(bool $isMember, bool $isStaff): int
    {
        return $isStaff ? self::STAFF : ($isMember ? self::MEMBERS : self::EVERYONE);
    }

    /** The audience a "To" value names, or null for a nick (a private message). */
    public static function fromTo(string $to): ?int
    {
        return match ($to) {
            ''              => self::EVERYONE,
            self::TO_MEMBERS => self::MEMBERS,
            self::TO_STAFF   => self::STAFF,
            default          => null,
        };
    }

    /** The tag shown before such a message ('' for everyone). */
    public static function tag(int $audience): string
    {
        return match ($audience) {
            self::MEMBERS => '[M]',
            self::STAFF   => '[S]',
            default       => '',
        };
    }
}
