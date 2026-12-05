<?php
declare(strict_types=1);

namespace AstrX\Chat;

use AstrX\Result\Result;
use AstrX\User\UserGroup;
use AstrX\User\UserSession;

/**
 * Owns chat identity and the live roster.
 *
 * A member's identity comes straight from their account session; a guest's is
 * a random token plus a chosen nick/colour kept in the PHP session. Presence
 * rows track status (waiting/active/kicked) and a heartbeat (last_seen) that
 * every frame refresh bumps — that heartbeat is what "online" and the
 * waiting-room countdown are both derived from.
 */
final class ChatPresenceService
{
    public const STATUS_WAITING = 0;
    public const STATUS_ACTIVE  = 1;
    public const STATUS_KICKED  = 2;
    public const STATUS_PENDING = 3;   // awaiting moderator approval (moderator-approval mode)

    private const SES_TOKEN  = 'astrx_chat_token';
    private const SES_NICK   = 'astrx_chat_nick';
    private const SES_COLOR  = 'astrx_chat_color';
    private const SES_JOINED  = 'astrx_chat_joined_ts';
    private const SES_IGNORE  = 'astrx_chat_ignore';
    private const SES_LAYOUT  = 'astrx_chat_layout_alt';
    private const SES_POSTBOX = 'astrx_chat_postbox_multiline';
    private const SES_DRAFT   = 'astrx_chat_draft';

    /** @var array<string, ?string> each identity's colour, looked up once per request */
    private array $colors = [];

    public function __construct(
        private readonly ChatPresenceRepository $repo,
        private readonly UserSession            $session,
        private readonly ChatConfig             $config,
        private readonly ChatSettingsService    $settings,
    ) {}

    // ── Identity ─────────────────────────────────────────────────────────────

    /** Current participant's identity, or null if a guest has not chosen a nick. */
    public function identity(): ?ChatIdentity
    {
        if ($this->session->isLoggedIn()) {
            $hex  = $this->session->userId();
            $nick = $this->session->displayName();
            if ($nick === '') {
                $nick = $this->session->username();
            }
            if ($nick === '') {
                $nick = 'user';
            }
            return new ChatIdentity($hex, true, $hex, $nick, $this->colorOf($hex, null), $this->session->userType()->value);
        }

        $token = $this->guestToken();
        $nick  = $this->guestNick();
        if ($token === '' || $nick === '') {
            return null;
        }
        return new ChatIdentity($token, false, null, $nick, $this->colorOf($token, $this->guestColor()), UserGroup::GUEST->value);
    }

    /**
     * The colour a participant's messages and name are shown in, or null when
     * the room does not colour names (allow_user_color off). In order:
     *   1. the colour they chose on the Profile page;
     *   2. for a guest, the one picked at the entry form;
     *   3. the room's default_color;
     *   4. otherwise a random one, fixed per identity (the same member always
     *      gets the same colour until they choose another).
     */
    private function colorOf(string $ident, ?string $picked): ?string
    {
        if (!$this->config->allowUserColor()) {
            return null;
        }
        if (array_key_exists($ident, $this->colors)) {
            return $this->colors[$ident];
        }
        $color = $this->settings->ownTextColor($ident) ?? $picked;
        if ($color === null || $color === '') {
            $default = $this->config->defaultColor();
            $color   = $default !== '' ? $default : ChatStyles::colorFor($ident);
        }
        return $this->colors[$ident] = $color;
    }

    public function currentIdent(): string
    {
        return $this->session->isLoggedIn() ? $this->session->userId() : $this->guestToken();
    }

    // ── Guest session profile ────────────────────────────────────────────────

    public function guestToken(): string
    {
        $v = $_SESSION[self::SES_TOKEN] ?? '';
        return is_string($v) ? $v : '';
    }

    public function ensureGuestToken(): string
    {
        $t = $this->guestToken();
        if ($t === '') {
            $t = bin2hex(random_bytes(16));
            $_SESSION[self::SES_TOKEN] = $t;
        }
        return $t;
    }

    public function guestNick(): string
    {
        $v = $_SESSION[self::SES_NICK] ?? '';
        return is_string($v) ? $v : '';
    }

    public function guestColor(): ?string
    {
        $v = $_SESSION[self::SES_COLOR] ?? null;
        return is_string($v) && $v !== '' ? $v : null;
    }

    public function setGuestProfile(string $nick, ?string $color): void
    {
        $_SESSION[self::SES_NICK] = $nick;
        if ($color !== null && $color !== '') {
            $_SESSION[self::SES_COLOR] = $color;
        } else {
            unset($_SESSION[self::SES_COLOR]);
        }
    }

    public function clearGuest(): void
    {
        unset($_SESSION[self::SES_TOKEN], $_SESSION[self::SES_NICK],
              $_SESSION[self::SES_COLOR], $_SESSION[self::SES_JOINED]);
    }

    // ── Join / status ────────────────────────────────────────────────────────

    /** @return Result<bool> */
    public function join(ChatIdentity $id, int $status, ?string $packedIp): Result
    {
        $_SESSION[self::SES_JOINED] = time();
        return $this->repo->upsert(
            $id->ident, $id->isMember, $id->userId, $id->nick, $id->color, $id->role, $status, $packedIp
        );
    }

    public function secondsSinceJoin(): int
    {
        $v  = $_SESSION[self::SES_JOINED] ?? 0;
        $ts = is_int($v) ? $v : 0;
        return $ts > 0 ? max(0, time() - $ts) : 0;
    }

    /** @return Result<bool> */
    public function heartbeat(string $ident): Result { return $this->repo->touch($ident); }
    /** @return Result<bool> */
    public function setActive(string $ident): Result { return $this->repo->setStatus($ident, self::STATUS_ACTIVE); }
    /** @return Result<bool> */
    public function kick(string $ident): Result { return $this->repo->setStatus($ident, self::STATUS_KICKED); }
    /** @return Result<bool> */
    public function leave(string $ident): Result { return $this->repo->remove($ident); }

    /** @return Result<array<string,mixed>|null> */
    public function presence(string $ident): Result { return $this->repo->find($ident); }

    /**
     * Bring the roster's colour for this participant up to date, when their
     * colour changed after they joined (a new choice on the Profile page, or
     * a row from before members were coloured). $row is their presence row,
     * or null to look it up.
     *
     * @param array<string,mixed>|null $row
     * @return Result<bool>
     */
    public function syncColor(string $ident, ?array $row = null): Result
    {
        unset($this->colors[$ident]);
        $id = $this->identity();
        if ($id === null || $id->ident !== $ident) {
            return Result::ok(false);
        }
        if ($row === null) {
            $found = $this->repo->find($ident);
            $row   = $found->isOk() ? $found->unwrap() : null;
            if ($row === null) {
                return Result::ok(false);
            }
        }
        $stored = is_string($row['color'] ?? null) && $row['color'] !== '' ? $row['color'] : null;
        if ($stored === $id->color) {
            return Result::ok(false);
        }
        return $this->repo->setColor($ident, $id->color);
    }

    /** Whether `$ident` chose to be hidden from the roster (incognito). */
    public function isHidden(string $ident): bool
    {
        return $this->settings->effective($ident)['incognito'];
    }

    // ── Roster ───────────────────────────────────────────────────────────────

    /**
     * @param bool $includeHidden staff pass true to also see incognito members
     *                            and guests still in the waiting room
     * @return Result<list<array<string,mixed>>>
     */
    public function onlineUsers(bool $includeHidden = false): Result
    {
        $this->repo->gcStale($this->staleCutoff());
        return $this->repo->online($this->onlineCutoff(), $includeHidden);
    }

    /** @return Result<int> */
    public function countOnline(): Result
    {
        return $this->repo->countOnline($this->onlineCutoff());
    }

    /**
     * Guests awaiting moderator approval, oldest request first. Recency-filtered
     * like the roster, so a guest who closes their tab drops off the queue.
     *
     * @return Result<list<array<string,mixed>>>
     */
    public function pending(): Result
    {
        return $this->repo->pending($this->onlineCutoff());
    }

    /** @return Result<list<array<string,mixed>>> every live session (moderator view) */
    public function allSessions(): Result
    {
        return $this->repo->allSessions($this->onlineCutoff());
    }

    /** @return Result<int> remove presences idle beyond the online window */
    public function logoutInactive(): Result
    {
        return $this->repo->logoutInactive($this->onlineCutoff());
    }

    /** @return Result<int> flip all guest presences to KICKED */
    public function kickGuests(): Result
    {
        return $this->repo->kickGuests();
    }

    /** True when at least one moderator/admin is currently active in the room. */
    public function anyModOnline(): bool
    {
        $r = $this->onlineUsers(true);
        if (!$r->isOk()) {
            return false;
        }
        foreach ($r->unwrap() as $u) {
            $roleVal = is_numeric($u['role'] ?? null) ? (int) $u['role'] : UserGroup::GUEST->value;
            $group   = UserGroup::tryFrom($roleVal);
            // Privilege is rank()-ordered, NOT the raw enum value.
            if ($group !== null && $group->rank() >= UserGroup::MOD->rank()) {
                return true;
            }
        }
        return false;
    }

    /** @return Result<array<string,mixed>|null> */
    public function findByNick(string $nick): Result
    {
        return $this->repo->findByNick($nick, $this->onlineCutoff());
    }

    /** True when $nick is not held by another live presence. */
    public function nickAvailableInRoster(string $nick, string $exceptIdent): bool
    {
        $r = $this->repo->nickTaken($nick, $exceptIdent, $this->onlineCutoff());
        return $r->isOk() ? ($r->unwrap() === false) : true;
    }

    public function waitingRoomSeconds(): int { return $this->config->waitingRoomSeconds(); }

    // ── Ignore list (per session; hides a nick's messages for this viewer) ─────

    /** @return list<string> lowercased nicks the current viewer has ignored */
    public function ignoredNicks(): array
    {
        $v = $_SESSION[self::SES_IGNORE] ?? [];
        if (!is_array($v)) { return []; }
        $out = [];
        foreach ($v as $n) {
            if (is_string($n) && $n !== '') { $out[] = $n; }
        }
        return $out;
    }

    public function isIgnored(string $nick): bool
    {
        return in_array(strtolower(trim($nick)), $this->ignoredNicks(), true);
    }

    /** Toggle a nick on/off the viewer's ignore list. No-op for an empty nick. */
    public function toggleIgnore(string $nick): void
    {
        $n = strtolower(trim($nick));
        if ($n === '') { return; }
        $cur = $this->ignoredNicks();
        $key = array_search($n, $cur, true);
        if ($key !== false) {
            unset($cur[$key]);
        } else {
            $cur[] = $n;
        }
        $_SESSION[self::SES_IGNORE] = array_values($cur);
    }

    // ── Layout preference (per session; swaps the pane arrangement, no-JS) ─────

    /** True when the viewer has toggled the alternate (mirrored) pane layout. */
    public function layoutAlt(): bool
    {
        return !empty($_SESSION[self::SES_LAYOUT]);
    }

    /** Flip the alternate-layout preference for this session. */
    public function toggleLayout(): void
    {
        $_SESSION[self::SES_LAYOUT] = $this->layoutAlt() ? 0 : 1;
    }

    /**
     * Post box mode: false = single-line input (Enter submits), true = multiline
     * textarea. Per session, defaulting to single-line like le-chat.
     */
    public function postboxMultiline(): bool
    {
        return !empty($_SESSION[self::SES_POSTBOX]);
    }

    /** Flip the post box between single-line and multiline for this session. */
    public function togglePostbox(): void
    {
        $_SESSION[self::SES_POSTBOX] = $this->postboxMultiline() ? 0 : 1;
    }

    /**
     * Hold what was typed in the post box, and to whom, across one redirect:
     * the post box switching modes shows it again in the other box.
     */
    public function keepDraft(string $content, string $to): void
    {
        if ($content === '' && $to === '') {
            unset($_SESSION[self::SES_DRAFT]);
            return;
        }
        $_SESSION[self::SES_DRAFT] = ['content' => $content, 'to' => $to];
    }

    /**
     * The draft kept by {@see keepDraft()}, once: it is cleared as it is read.
     *
     * @return array{content: string, to: string}
     */
    public function takeDraft(): array
    {
        $d = $_SESSION[self::SES_DRAFT] ?? null;
        unset($_SESSION[self::SES_DRAFT]);
        $content = is_array($d) && is_string($d['content'] ?? null) ? $d['content'] : '';
        $to      = is_array($d) && is_string($d['to'] ?? null) ? $d['to'] : '';
        return ['content' => $content, 'to' => $to];
    }

    private function onlineCutoff(): string
    {
        return date('Y-m-d H:i:s', time() - $this->config->onlineWindowSecs());
    }

    private function staleCutoff(): string
    {
        return date('Y-m-d H:i:s', time() - max(3600, $this->config->onlineWindowSecs() * 4));
    }
}
