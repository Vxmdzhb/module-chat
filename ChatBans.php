<?php
declare(strict_types=1);

namespace AstrX\Chat;

use AstrX\User\Ban\Ban;
use AstrX\User\Ban\BanlistRepository;
use AstrX\User\Ban\SiteBans;
use AstrX\Result\Result;

/**
 * Who is kept out of the chat: a ban under any route (the chat's own kicks
 * and bans, and the site's) on the nick, the account or the address.
 *
 * An address many visitors share (a Tor hidden service's loopback, see
 * SiteBans::isSharedAddress()) is never matched nor banned: one kick would
 * otherwise keep every onion visitor out. The nick and the account still are.
 */
final class ChatBans
{
    public function __construct(
        private readonly BanlistRepository $banlist,
        private readonly SiteBans          $siteBans,
    ) {}

    /**
     * The ban keeping this participant out, or null. A failed lookup keeps
     * nobody out; its diagnostics come with the result.
     *
     * @return Result<Ban|null>
     */
    public function find(string $nick, string $ip, ?string $hexUserId = null): Result
    {
        $lookups = [];
        if ($nick !== '') {
            $lookups[] = fn (): Result => $this->banlist->activeBanFor('nick', $nick);
        }
        if ($hexUserId !== null && $hexUserId !== '') {
            $lookups[] = fn (): Result => $this->banlist->activeBanFor('user', $hexUserId);
        }
        if ($this->banIp($ip) !== '') {
            $lookups[] = fn (): Result => $this->banlist->activeBanForIp($ip);
        }
        foreach ($lookups as $lookup) {
            /** @var Result<array{id:int, ban_route:string, reason:string, end:int|null}|null> $found */
            $found = $lookup();
            if (!$found->isOk()) {
                return Result::err(null, $found->diagnostics());
            }
            $row = $found->unwrap();
            if ($row !== null) {
                return Result::ok(new Ban($row['id'], $row['ban_route'], $row['reason'], $row['end']));
            }
        }
        return Result::ok(null);
    }

    /** The address to put in a ban: '' when there is none, or it is shared. */
    public function banIp(string $ip): string
    {
        return $ip !== '' && !$this->siteBans->isSharedAddress($ip) ? $ip : '';
    }
}
