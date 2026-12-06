<?php
declare(strict_types=1);

namespace AstrX\Chat\Controller;

use AstrX\Auth\Gate;
use AstrX\Chat\ChatConfig;
use AstrX\Chat\ChatSound;
use AstrX\Chat\ChatIdentity;
use AstrX\Chat\ChatAudience;
use AstrX\Chat\ChatPermission;
use AstrX\Chat\ChatPmService;
use AstrX\Chat\ChatPresenceService;
use AstrX\Chat\ChatReportService;
use AstrX\Chat\ChatService;
use AstrX\Chat\ChatSettingsService;
use AstrX\Chat\ChatStyles;
use AstrX\Csrf\CsrfHandler;
use AstrX\Http\Request;
use AstrX\Http\Response;
use AstrX\I18n\Translator;
use AstrX\Result\DiagnosticsCollector;
use AstrX\Result\Result;
use AstrX\Routing\UrlGenerator;
use AstrX\Session\PrgHandler;
use AstrX\Theme\ThemeService;
use AstrX\Kernel\AbstractController;

/**
 * The auto-refreshing message pane, served as the <iframe> body of the chat
 * shell. Page row: WORDING_CHAT_STREAM, template=0.
 *
 * The ONLY part of the chat that reloads. It emits its own HTML document — but,
 * unlike a bare frame, it inlines the ACTIVE THEME stylesheet and wraps its body
 * in the theme's own `#wrap`/`#main` containers, so the pane reads exactly like
 * the rest of the site (right colours, right font) on every theme instead of
 * black-on-black. A `<meta http-equiv="refresh">` re-fetches just this iframe.
 *
 * Content: the single room's public messages AND this viewer's private messages,
 * merged into one time-ordered feed (le-chat shows PMs inline). Each public
 * message carries a delete control when the viewer may remove it. Message bodies
 * are pre-rendered to safe HTML by the service and emitted raw; everything else
 * is escaped. Frames never redirect — a viewer who is not an active participant
 * gets a small "join the chat" document instead.
 */
final class ChatStreamController extends AbstractController
{
    private const FORM = 'chat_stream';

    public function __construct(
        DiagnosticsCollector                 $collector,
        private readonly Request             $request,
        private readonly ChatService         $chat,
        private readonly ChatPmService       $pm,
        private readonly ChatPresenceService $presence,
        private readonly ChatReportService   $reports,
        private readonly ChatSettingsService $settings,
        private readonly ChatConfig          $config,
        private readonly ThemeService        $themeService,
        private readonly CsrfHandler         $csrf,
        private readonly PrgHandler          $prg,
        private readonly UrlGenerator        $urlGen,
        private readonly Translator          $t,
        private readonly Gate                $gate,
    ) {
        parent::__construct($collector);
    }

    /** @return Result<mixed> */
    public function handle(): Result
    {
        $this->t->load('Chat');

        $prgToken = $this->request->query()->get($this->prg->tokenQueryKey());
        if (is_string($prgToken) && $prgToken !== '') {
            $this->processSubmission($prgToken);
            Response::redirect($this->streamUrl())->send()->drainTo($this->collector);
            exit;
        }

        $this->renderStream();
        return $this->ok();
    }

    // -------------------------------------------------------------------------
    // POST handling (delete a message)
    // -------------------------------------------------------------------------

    private function processSubmission(string $prgToken): void
    {
        $posted = $this->prg->pull($prgToken) ?? [];

        $csrf = $this->csrf->verify(self::FORM, self::mStr($posted, '_csrf', ''));
        if (!$csrf->isOk()) {
            $csrf->drainTo($this->collector);
            return;
        }

        $action = self::mStr($posted, 'action', '');
        if ($action === 'delete') {
            $id = self::mInt($posted, 'id', 0);
            if ($id > 0) {
                $this->chat->deleteMessage($id)->drainTo($this->collector);
            }
        } elseif ($action === 'report') {
            $id = self::mInt($posted, 'id', 0);
            if ($id > 0 && $this->gate->can(ChatPermission::REPORT)) {
                $this->reports->report($id, $this->presence->currentIdent())->drainTo($this->collector);
            }
        }
    }

    // -------------------------------------------------------------------------
    // Rendering
    // -------------------------------------------------------------------------

    private function renderStream(): void
    {
        $refresh  = $this->refreshSecs();
        $identity = $this->presence->identity();

        if ($identity === null || !$this->isActive($identity->ident)) {
            // The stay in the chat is over (left, timed out, kicked): say so
            // once and stop refreshing, instead of reloading a "join" link
            // every few seconds (which also kept moving a screen reader).
            $joinUrl = $this->urlGen->toPage($this->t->t('WORDING_CHAT_LOGIN'));
            $why     = $identity === null ? 'chat.ended.none' : $this->endReason($identity->ident);
            $body    = '<p class="chat-ended" role="status">' . $this->esc($this->t->t($why)) . ' '
                . '<a href="' . $this->esc($joinUrl) . '" target="_top">'
                . $this->esc($this->t->t('chat.join_prompt')) . '</a></p>';
            $this->emitDoc($body, 0);
        }

        $this->presence->heartbeat($identity->ident)->drainTo($this->collector);

        $settings       = $this->settings->effective($identity->ident);
        $showTimestamps = self::mBool($settings, 'show_timestamps');

        // Per-user message order (null = follow the room default) and personal
        // font / size / background applied on top of the theme.
        $sortDir     = $settings['sort_dir'] ?? null;
        $newestFirst = $sortDir === null ? $this->config->newestFirst() : ($sortDir === 1);
        $personalCss = ChatStyles::personalFrameCss(
            is_string($settings['font_family'] ?? null) ? (string) $settings['font_family'] : '',
            self::mInt($settings, 'font_size', 16),
            is_string($settings['bg_color'] ?? null) ? (string) $settings['bg_color'] : '',
        );
        $tz = is_string($settings['timezone'] ?? null) ? (string) $settings['timezone'] : '';

        $messagesResult = $this->chat->messages();
        $messagesResult->drainTo($this->collector);
        $publicRows = $messagesResult->isOk() ? $messagesResult->unwrap() : [];

        // Merge in this viewer's private messages so they appear inline.
        $pmRows = [];
        if ($this->config->allowPm()) {
            $pmResult = $this->pm->inbox($identity->ident);
            $pmResult->drainTo($this->collector);
            $pmRows = $pmResult->isOk() ? $pmResult->unwrap() : [];
        }

        // Paused: the pane stops refreshing, so it stays where it was scrolled
        // to (a refresh reloads the frame, and the browser starts it again at
        // the newest message). Pause/Resume sits in the pane's corner.
        $held    = self::queryInt($this->request, 'hold', 0) === 1;
        $holdBar = '<p class="chat-hold">'
            . '<a href="' . $this->esc($this->streamUrl(!$held)) . '"'
            . ($held ? ' class="chat-held"' : '') . '>'
            . $this->esc($this->t->t($held ? 'chat.resume' : 'chat.pause')) . '</a></p>';

        $sound = $held ? '' : $this->soundFor($identity, self::mInt($settings, 'sound', 0), $publicRows, $pmRows);
        $audio = $sound === '' ? '' : '<audio autoplay src="' . $this->esc(ChatSound::dataUri($sound)) . '"></audio>';

        $this->emitDoc(
            $holdBar . $audio . $this->renderFeed($identity, $publicRows, $pmRows, $showTimestamps, $newestFirst, $tz),
            $held ? 0 : $refresh,
            $personalCss,
            !$newestFirst,
        );
    }

    /**
     * @param list<array<string,mixed>> $publicRows oldest-first public messages
     * @param list<array<string,mixed>> $pmRows      this viewer's PM lines
     */
    private function renderFeed(ChatIdentity $viewer, array $publicRows, array $pmRows, bool $showTimestamps, bool $newestFirst, string $tz): string
    {
        /** @var list<array{kind:string, ts:int, row:array<string,mixed>}> $items */
        $items = [];
        foreach ($publicRows as $r) {
            $items[] = ['kind' => 'msg', 'ts' => self::mInt($r, 'created_ts', 0), 'row' => $r];
        }
        foreach ($pmRows as $r) {
            $items[] = ['kind' => 'pm', 'ts' => self::mInt($r, 'created_ts', 0), 'row' => $r];
        }
        // Admin greeting / public notes board, shown above the feed (and on an
        // empty room). Pre-rendered by the service through the same BBCode
        // pipeline as messages: multi-line + formatted, already a safe fragment.
        $greetingBody = $this->chat->greetingHtml();
        $greetingHtml = $greetingBody !== ''
            ? '<div class="chat-greeting">' . $greetingBody . '</div>'
            : '';

        if ($items === []) {
            return $greetingHtml . '<p class="chat-empty">' . $this->esc($this->t->t('chat.no_messages')) . '</p>';
        }

        usort($items, static fn(array $a, array $b): int => $a['ts'] <=> $b['ts']);
        if ($newestFirst) {
            $items = array_reverse($items);
        }

        $prgId        = $this->prg->createId($this->streamUrl());
        $token        = $this->csrf->generate(self::FORM);
        $deleteLabel  = $this->t->t('chat.delete');
        $reportLabel  = $this->t->t('chat.report');
        // Report is for those granted chat.report (moderators by default).
        $canReport    = $this->gate->can(ChatPermission::REPORT);
        $linkProfiles = $this->config->namesLinkToProfile();
        $tsFormat     = $this->config->timestampFormat();
        // A profile by id: /en/profile/uid/<hex> (ProfileController reads both forms).
        $profileBase  = $this->urlGen->paramPrefix($this->urlGen->toPage($this->t->t('WORDING_PROFILE')), 'uid');
        $fileBase     = $this->urlGen->paramPrefix($this->urlGen->toPage($this->t->t('WORDING_CHAT_FILE')), 't');
        $pmTag        = $this->t->t('chat.pm_tag');
        $fromWord     = $this->t->t('chat.pm.from');
        $toWord       = $this->t->t('chat.pm.to');
        $ignored      = $this->presence->ignoredNicks();   // lowercased nicks the viewer muted

        $out = $greetingHtml . '<ul class="chat-messages" role="log" aria-label="'
            . $this->esc($this->t->t('chat.messages')) . '">';
        foreach ($items as $item) {
            $row      = $item['row'];
            $timeHtml = '';
            if ($showTimestamps) {
                $ts = self::mInt($row, 'created_ts', 0);
                if ($ts > 0) {
                    $timeHtml = '<span class="chat-time">' . $this->esc($this->fmtTime($ts, $tsFormat, $tz)) . '</span> ';
                }
            }

            if ($item['kind'] === 'pm') {
                $incoming = self::mBool($row, 'incoming');
                $who      = $incoming ? self::mStr($row, 'from_nick', '') : self::mStr($row, 'to_nick', '');
                // Hide incoming PMs from anyone the viewer has ignored.
                if ($incoming && in_array(strtolower($who), $ignored, true)) {
                    continue;
                }
                $dir      = $incoming ? $fromWord : $toWord;
                $style    = ChatStyles::colorStyle(self::mStr($row, 'color', ''));
                $cls      = 'chat-msg chat-pm ' . ($incoming ? 'chat-pm-in' : 'chat-pm-out chat-own');
                if (self::mBool($row, 'action')) {
                    // "/me waves" to someone: "PM from x: * x waves".
                    $actor = $incoming ? $who : $viewer->nick;
                    $out .= '<li class="' . $cls . ' chat-action">' . $timeHtml
                        . '<span class="chat-pm-tag">' . $this->esc($pmTag) . ' ' . $this->esc($dir) . ' '
                        . '<span class="chat-user"' . $style . '>' . $this->esc($who) . '</span>:</span> '
                        . '<span class="chat-sep">*</span> ' . $this->esc($actor) . ' '
                        . '<span class="chat-body"' . $style . '>' . self::mStr($row, 'html', '') . '</span></li>';
                    continue;
                }
                $out .=
                    '<li class="' . $cls . '">'
                    . $timeHtml
                    . '<span class="chat-pm-tag">' . $this->esc($pmTag) . ' ' . $this->esc($dir) . ' '
                    . '<span class="chat-user"' . $style . '>' . $this->esc($who) . '</span>:</span> '
                    . '<span class="chat-body">' . self::mStr($row, 'html', '') . '</span>'
                    . '</li>';
                continue;
            }

            $id       = self::mInt($row, 'id', 0);
            $isMember = self::mBool($row, 'is_member');
            if ($isMember) {
                $display = self::mStr($row, 'user_display_name', '');
                if ($display === '') {
                    $display = self::mStr($row, 'nick', '');
                }
            } else {
                $display = self::mStr($row, 'nick', '');
            }

            // Moderator broadcast — a prominent announcement rendered from the
            // moderator's own (BBCode) text; bypasses the ignore list and colours.
            if (self::mStr($row, 'type', 'user') === 'broadcast') {
                $out .= '<li class="chat-msg chat-broadcast">'
                    . $timeHtml
                    . '<span class="chat-broadcast-tag">' . $this->esc($this->t->t('chat.broadcast_tag')) . '</span> '
                    . '<span class="chat-body">' . self::mStr($row, 'html', '') . '</span>'
                    . '</li>';
                continue;
            }

            // Hide public messages authored by anyone the viewer has ignored
            // (but never staff's, where staff cannot be ignored).
            $fromStaff = $isMember && in_array(self::mInt($row, 'user_type', -1), [1, 2], true);
            if (in_array(strtolower($display), $ignored, true) && !($fromStaff && $this->config->staffUnignorable())) {
                continue;
            }

            // System line (join/leave/moderation) — localised per viewer; the
            // body is a language-neutral token, never user text. No colour/delete.
            if (self::mStr($row, 'type', 'user') === 'system') {
                $phrase = match (self::mStr($row, 'content', '')) {
                    'leave'  => $this->t->t('chat.sys.leave'),
                    'kicked' => $this->t->t('chat.sys.kicked'),
                    'banned' => $this->t->t('chat.sys.banned'),
                    'purged' => $this->t->t('chat.sys.purged'),
                    default  => $this->t->t('chat.sys.join'),
                };
                $out .= '<li class="chat-msg chat-system">'
                    . $timeHtml
                    . '<span class="chat-sep">*</span> '
                    . '<span class="chat-user">' . $this->esc($display) . '</span> '
                    . '<span class="chat-body">' . $this->esc($phrase) . '</span>'
                    . '</li>';
                continue;
            }

            $style    = ChatStyles::colorStyle(self::mStr($row, 'color', ''));
            $nameHtml = $this->authorHtml($display, $isMember, self::mStr($row, 'user_id', ''), $style, $linkProfiles, $profileBase);
            $bodyHtml = self::mStr($row, 'html', '');
            $isAction = self::mStr($row, 'type', 'user') === 'action';
            // Classes a theme or a member's CSS can style by: who wrote it, in
            // what role, whether it is the viewer's own, whether it names them,
            // and who it is for.
            $audience = self::mInt($row, 'audience', ChatAudience::EVERYONE);
            $classes  = ['chat-msg', $isAction ? 'chat-action' : 'chat-say', $isMember ? 'chat-from-member' : 'chat-from-guest',
                         'chat-role-' . self::roleClass($isMember, self::mInt($row, 'user_type', -1))];
            if (self::isOwn($viewer, $row)) {
                $classes[] = 'chat-own';
            } elseif (self::mentions(self::mStr($row, 'content', ''), $viewer->nick)) {
                $classes[] = 'chat-mention';
            }
            $audTag = '';
            if ($audience !== ChatAudience::EVERYONE) {
                $classes[] = $audience === ChatAudience::STAFF ? 'chat-aud-staff' : 'chat-aud-members';
                $audTag    = '<span class="chat-aud-tag" title="' . $this->esc($this->t->t('chat.aud_title.' . $audience)) . '">'
                    . $this->esc(ChatAudience::tag($audience)) . '</span> ';
            }
            $classAttr = ' class="' . implode(' ', $classes) . '"';

            $deleteHtml = '';
            if ($this->chat->canDeleteMessage($row)) {
                $deleteHtml =
                    '<form method="post" class="chat-del">'
                    . '<input type="hidden" name="prg_id" value="' . $this->esc($prgId) . '">'
                    . '<input type="hidden" name="_csrf" value="' . $this->esc($token) . '">'
                    . '<input type="hidden" name="action" value="delete">'
                    . '<input type="hidden" name="id" value="' . $id . '">'
                    . '<button type="submit">' . $this->esc($deleteLabel) . '</button>'
                    . '</form>';
            }

            $attachHtml = $this->attachmentHtml($row['attachment'] ?? null, $fileBase);

            // #132: a Report control on every participant message → moderator
            // queue, for whoever may report.
            $reportHtml = !$canReport ? '' :
                '<form method="post" class="chat-report">'
                . '<input type="hidden" name="prg_id" value="' . $this->esc($prgId) . '">'
                . '<input type="hidden" name="_csrf" value="' . $this->esc($token) . '">'
                . '<input type="hidden" name="action" value="report">'
                . '<input type="hidden" name="id" value="' . $id . '">'
                . '<button type="submit">' . $this->esc($reportLabel) . '</button>'
                . '</form>';

            if ($isAction) {
                // Emote: "* nick does something" — no colon, italicised via CSS.
                $out .=
                    '<li' . $classAttr . ' id="m' . $id . '">'
                    . $timeHtml . $audTag
                    . '<span class="chat-sep">*</span> '
                    . $nameHtml . ' '
                    . '<span class="chat-body"' . $style . '>' . $bodyHtml . '</span>'
                    . ($deleteHtml !== '' ? ' ' . $deleteHtml : '')
                    . ($reportHtml !== '' ? ' ' . $reportHtml : '')
                    . $attachHtml
                    . '</li>';
            } else {
                $out .=
                    '<li' . $classAttr . ' id="m' . $id . '">'
                    . $timeHtml . $audTag
                    . $nameHtml
                    . '<span class="chat-sep">:</span> '
                    . '<span class="chat-body"' . $style . '>' . $bodyHtml . '</span>'
                    . ($deleteHtml !== '' ? ' ' . $deleteHtml : '')
                    . ($reportHtml !== '' ? ' ' . $reportHtml : '')
                    . $attachHtml
                    . '</li>';
            }
        }
        $out .= '</ul>';

        return $out;
    }

    /**
     * A member is bold + underline and (when configured) linked to their profile;
     * a guest is plain. $style is a pre-built ` style="..."` attribute or ''.
     */
    private function authorHtml(
        string $display,
        bool   $isMember,
        string $hexUserId,
        string $style,
        bool   $linkProfiles,
        string $profileBase,
    ): string {
        $inner = $this->esc($display);

        if ($isMember) {
            if ($linkProfiles && $hexUserId !== '') {
                $url = $profileBase . rawurlencode($hexUserId);
                return '<a class="chat-user chat-member" href="' . $this->esc($url) . '"' . $style . ' target="_top">'
                    . $inner . '</a>';
            }
            return '<span class="chat-user chat-member"' . $style . '>' . $inner . '</span>';
        }

        return '<span class="chat-user chat-guest"' . $style . '>' . $inner . '</span>';
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /** Why a participant is no longer in the chat, as a catalog key. */
    private function endReason(string $ident): string
    {
        $r = $this->presence->presence($ident);
        $p = $r->isOk() ? $r->unwrap() : null;
        return match (true) {
            $p === null => 'chat.ended.gone',
            self::mInt($p, 'status', 0) === ChatPresenceService::STATUS_KICKED => 'chat.ended.kicked',
            default => 'chat.ended.waiting',
        };
    }

    /**
     * The sound for what arrived since the pane last showed (ChatSound), or
     * '' for none. The first look only notes what is there.
     *
     * @param list<array<string,mixed>> $publicRows
     * @param list<array<string,mixed>> $pmRows
     */
    private function soundFor(ChatIdentity $viewer, int $want, array $publicRows, array $pmRows): string
    {
        $maxPub = 0;
        foreach ($publicRows as $r) {
            $maxPub = max($maxPub, self::mInt($r, 'id', 0));
        }
        $maxPm = 0;
        foreach ($pmRows as $r) {
            $maxPm = max($maxPm, self::mInt($r, 'id', 0));
        }
        $seen = is_array($_SESSION['_chat_seen'] ?? null) ? $_SESSION['_chat_seen'] : null;
        $_SESSION['_chat_seen'] = ['pub' => $maxPub, 'pm' => $maxPm];
        if ($want === ChatSettingsService::SOUND_OFF || $seen === null) {
            return '';
        }
        $lastPub = is_int($seen['pub'] ?? null) ? $seen['pub'] : PHP_INT_MAX;
        $lastPm  = is_int($seen['pm'] ?? null) ? $seen['pm'] : PHP_INT_MAX;
        $ignored = $this->presence->ignoredNicks();
        foreach ($pmRows as $r) {
            if (self::mInt($r, 'id', 0) > $lastPm && self::mBool($r, 'incoming')
                && !in_array(strtolower(self::mStr($r, 'from_nick', '')), $ignored, true)) {
                return ChatSound::PM;
            }
        }
        if ($want < ChatSettingsService::SOUND_MENTIONS) {
            return '';
        }
        $any = false;
        foreach ($publicRows as $r) {
            if (self::mInt($r, 'id', 0) <= $lastPub || self::isOwn($viewer, $r)
                || !in_array(self::mStr($r, 'type', 'user'), ['user', 'action', 'broadcast'], true)) {
                continue;
            }
            if (self::mentions(self::mStr($r, 'content', ''), $viewer->nick)) {
                return ChatSound::MENTION;
            }
            $any = true;
        }
        return $any && $want >= ChatSettingsService::SOUND_ALL ? ChatSound::MESSAGE : '';
    }

    /** @param array<string,mixed> $row */
    private static function isOwn(ChatIdentity $viewer, array $row): bool
    {
        $uid = self::mStr($row, 'user_id', '');
        return $viewer->isMember
            ? $uid !== '' && $uid === $viewer->userId
            : $uid === '' && self::mStr($row, 'nick', '') === $viewer->nick;
    }

    /** Whether a message names `$nick` as a word of its own. */
    public static function mentions(string $text, string $nick): bool
    {
        $nick = trim($nick);
        return $nick !== '' && preg_match('/(?<![\p{L}\p{N}_])@?' . preg_quote($nick, '/') . '(?![\p{L}\p{N}_])/iu', $text) === 1;
    }

    /** The role part of a message's class. */
    private static function roleClass(bool $isMember, int $userType): string
    {
        if (!$isMember) {
            return 'guest';
        }
        return match ($userType) {
            1       => 'admin',
            2       => 'mod',
            default => 'member',
        };
    }

    private function isActive(string $ident): bool
    {
        $r = $this->presence->presence($ident);
        $p = $r->isOk() ? $r->unwrap() : null;
        return $p !== null
            && self::mInt($p, 'status', ChatPresenceService::STATUS_WAITING) === ChatPresenceService::STATUS_ACTIVE;
    }

    private function refreshSecs(): int
    {
        $requested = self::queryInt($this->request, 'refresh', $this->config->defaultRefreshSecs());
        $floor     = max(1, $this->config->minRefreshSecs());
        $ceil      = max($floor, $this->config->maxRefreshSecs());
        return max($floor, min($ceil, $requested));
    }

    private function streamUrl(bool $hold = false): string
    {
        $params = ['refresh' => (string) $this->refreshSecs()];
        if ($hold) {
            $params['hold'] = '1';
        }
        return $this->urlGen->toPage($this->t->t('WORDING_CHAT_STREAM'), $params);
    }

    /**
     * Emit the auto-refreshing pane: the active theme stylesheet + the chat CSS,
     * with the body wrapped in the theme's own containers so it inherits the
     * theme's colours. Hard-stops (raw-bytes controller).
     *
     * $refresh 0 leaves the pane still (paused). $fromBottom, for the oldest-
     * first order, makes the pane open at its end, where the newest message is.
     */
    private function emitDoc(string $body, int $refresh, string $personalCss = '', bool $fromBottom = false): never
    {
        $title    = $this->esc($this->t->t('chat.messages'));
        $themeCss = $this->themeService->activeStylesheetContent();
        $chatCss  = ChatStyles::frameCss();

        http_response_code(200);
        if (!headers_sent()) {
            header('Content-Type: text/html; charset=utf-8');
            header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
            header('X-Frame-Options: SAMEORIGIN');
        }

        echo "<!DOCTYPE html>\n<html>\n<head>\n<meta charset=\"utf-8\">\n"
            . ($refresh > 0 ? "<meta http-equiv=\"refresh\" content=\"{$refresh}\">\n" : '')
            . "<title>{$title}</title>\n"
            . "<style>\n{$themeCss}\n{$chatCss}\n{$personalCss}\n</style>\n</head>\n"
            . '<body' . ($fromBottom ? ' class="chat-from-bottom"' : '') . "><div id=\"wrap\"><div id=\"main\">\n{$body}\n</div></div>\n</body>\n</html>";
        exit;
    }

    /** Format a timestamp in the viewer's timezone, falling back to server-local. */
    private function fmtTime(int $ts, string $fmt, string $tz): string
    {
        if ($tz !== '' && ChatStyles::isValidTimezone($tz)) {
            try {
                return (new \DateTimeImmutable('@' . $ts))->setTimezone(new \DateTimeZone($tz))->format($fmt);
            } catch (\Exception) {
                // fall through to server-local formatting
            }
        }
        return date($fmt, $ts);
    }

    /**
     * Inline <img> for a message's image attachment (or '' if none). The token is
     * strictly hex-validated; the serve route (ChatFileController) sends it with
     * no-referrer + nosniff headers. The link opens the full image in a new tab.
     *
     * @param mixed $att the row's 'attachment' field (array|null)
     */
    private function attachmentHtml(mixed $att, string $fileBase): string
    {
        if (!is_array($att)) {
            return '';
        }
        $tok = is_scalar($att['token'] ?? null) ? (string) $att['token'] : '';
        if (strlen($tok) !== 32 || !ctype_xdigit($tok)) {
            return '';
        }
        $w   = is_scalar($att['width'] ?? null)  ? (int) $att['width']  : 0;
        $h   = is_scalar($att['height'] ?? null) ? (int) $att['height'] : 0;
        $dim = ($w > 0 && $h > 0) ? ' width="' . $w . '" height="' . $h . '"' : '';
        $url = $this->esc($fileBase . $tok);
        return '<div class="chat-attachment"><a href="' . $url . '" target="_blank" rel="noopener noreferrer nofollow">'
            . '<img src="' . $url . '"' . $dim . ' alt="" referrerpolicy="no-referrer" loading="lazy"></a></div>';
    }

    private function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
