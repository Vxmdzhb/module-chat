<?php
declare(strict_types=1);

namespace AstrX\Chat\Controller;

use AstrX\Auth\Gate;
use AstrX\Chat\ChatAudience;
use AstrX\Chat\ChatBans;
use AstrX\Chat\ChatConfig;
use AstrX\Chat\ChatIdentity;
use AstrX\Chat\ChatPermission;
use AstrX\Chat\ChatPmService;
use AstrX\Chat\ChatPresenceService;
use AstrX\Chat\ChatService;
use AstrX\Http\Request;
use AstrX\I18n\DiagnosticRenderer;
use AstrX\I18n\Translator;
use AstrX\Kernel\AbstractController;
use AstrX\Kernel\ReadsPathSegments;
use AstrX\OAuth\OAuthHttp;
use AstrX\OAuth\OAuthScopes;
use AstrX\OAuth\OAuthService;
use AstrX\Result\DiagnosticsCollector;
use AstrX\Result\Result;
use AstrX\User\Ban\Ban;
use AstrX\User\UserRepository;
use AstrX\User\UserSession;

/**
 * The chat's API, for bots and apps (/chat-api, JSON).
 *
 * A bot acts as a member, with a token in an Authorization: Bearer header:
 *   - an OAuth access token granted the "chat" scope — the member allowed
 *     the app on the consent page, and can revoke it under User → Apps;
 *   - or one of the member's API keys.
 * Cookies are not accepted, so a web page cannot use a visitor's session.
 * Everything the room's rules say holds: bans, kicks, mutes, the flood
 * limit, filters, the censor, audiences, who takes private messages.
 *
 *   GET  ?since=<id>&limit=<1-200>[&pm=1]
 *        the room's messages after <id>, oldest first, at most <limit> (poll
 *        again from last_id for the rest; without since: the latest), who is
 *        online, and
 *        with pm=1 the member's private messages (which marks them read)
 *   POST text=<message>[&to=<nick>][&audience=everyone|members|staff]
 *        a message to the room, or with `to` a private message; JSON bodies
 *        work too. "/me waves" is an action, as in the room.
 *
 * Using the API puts the member in the room, as opening the chat would.
 */
final class ChatApiController extends AbstractController implements ReadsPathSegments
{
    private const int MAX_BODY = 65536;

    public function __construct(
        DiagnosticsCollector                 $collector,
        private readonly Request             $request,
        private readonly UserSession         $session,
        private readonly UserRepository      $users,
        private readonly OAuthService        $oauth,
        private readonly ChatService         $chat,
        private readonly ChatPmService       $pm,
        private readonly ChatPresenceService $presence,
        private readonly ChatBans            $bans,
        private readonly ChatConfig          $config,
        private readonly Gate                $gate,
        private readonly DiagnosticRenderer  $diagnostics,
        private readonly Translator          $t,
    ) {
        parent::__construct($collector);
    }

    /** @return Result<mixed> */
    public function handle(): Result
    {
        $this->t->load('Chat');
        $identity = $this->authenticate();

        if (!$this->config->chatEnabled() && $this->gate->cannot(ChatPermission::MODERATE)) {
            OAuthHttp::json(503, ['error' => 'chat_disabled', 'error_description' => $this->config->disabledMessage()]);
        }
        $ban = $this->bans->find($identity->nick, $this->request->ip(), $identity->userId)
            ->drainTo($this->collector)->valueOr(null);
        if ($ban instanceof Ban) {
            $this->presence->leave($identity->ident)->drainTo($this->collector);
            OAuthHttp::json(403, ['error' => 'banned', 'error_description' => 'this account is banned from the chat']);
        }
        $this->enterRoom($identity);

        if (OAuthHttp::isPost($this->request)) {
            $this->post($identity);
        }
        $this->read($identity);
    }

    /** The member the bearer token acts for; anything else ends with a 401. */
    private function authenticate(): ChatIdentity
    {
        $token = $this->request->bearerToken() ?? '';
        if ($token === '') {
            self::unauthorized('send a token: Authorization: Bearer <token>');
        }
        // An API key was checked before this page ran, and signed the member in.
        if (!$this->session->isLoggedIn()) {
            $uid = $this->oauth->bearer($token, OAuthScopes::CHAT);
            $row = $uid === null ? null : $this->users->findById($uid)->drainTo($this->collector)->valueOr(null);
            if (!is_array($row) || !is_string($row['id'] ?? null)) {
                self::unauthorized('the token is unknown, expired, revoked, or was not granted the chat scope');
            }
            /** @var array{id:string,username:string,display_name:string,type:int,verified:int|bool,avatar:int|bool,mailbox?:string,theme?:string|null} $row */
            $this->session->loginFromApiKey($row);
        }
        $identity = $this->presence->identity();
        if ($identity === null || !$identity->isMember) {
            self::unauthorized('the token does not sign a member in');
        }
        return $identity;
    }

    /** In the room as opening the chat would put them: joined, or refused. */
    private function enterRoom(ChatIdentity $identity): void
    {
        $pr = $this->presence->presence($identity->ident)->drainTo($this->collector);
        $p  = $pr->isOk() ? $pr->unwrap() : null;
        if ($p === null) {
            $this->presence->join($identity, ChatPresenceService::STATUS_ACTIVE, $this->request->packedIp())->drainTo($this->collector);
            $this->chat->postSystem($identity->nick, 'join', $identity->ident)->drainTo($this->collector);
            return;
        }
        $status = self::mInt($p, 'status', ChatPresenceService::STATUS_ACTIVE);
        if ($status === ChatPresenceService::STATUS_KICKED) {
            $this->presence->leave($identity->ident)->drainTo($this->collector);
            OAuthHttp::json(403, ['error' => 'kicked', 'error_description' => 'kicked from the chat; try again later']);
        }
        if ($status !== ChatPresenceService::STATUS_ACTIVE) {
            OAuthHttp::json(403, ['error' => 'waiting', 'error_description' => 'waiting to be let in']);
        }
        $this->presence->heartbeat($identity->ident)->drainTo($this->collector);
    }

    private function post(ChatIdentity $identity): never
    {
        $in = $this->input();
        $text     = is_string($in['text'] ?? null) ? $in['text'] : '';
        $to       = is_string($in['to'] ?? null) ? trim($in['to']) : '';
        $audience = match (is_string($in['audience'] ?? null) ? $in['audience'] : 'everyone') {
            'members' => ChatAudience::MEMBERS,
            'staff'   => ChatAudience::STAFF,
            'everyone', '' => ChatAudience::EVERYONE,
            default   => -1,
        };
        if ($audience < 0) {
            OAuthHttp::json(400, ['error' => 'invalid_request', 'error_description' => 'audience: everyone, members or staff']);
        }
        $sent = $to !== ''
            ? $this->pm->send($identity, $to, $text, $this->request->packedIp())
            : $this->chat->post($identity, $text, $this->request->packedIp(), null, $audience);
        if ($sent->isOk()) {
            OAuthHttp::json(201, ['ok' => true, 'id' => $sent->unwrap(), 'private' => $to !== '']);
        }
        $problems = [];
        foreach ($sent->diagnostics() as $d) {
            $problems[] = ['id' => $d->id(), 'message' => $this->diagnostics->render($d)];
        }
        $flood = array_filter($problems, static fn (array $p): bool => in_array($p['id'], ['astrx.chat/flood', 'astrx.chat/muted'], true));
        OAuthHttp::json($flood !== [] ? 429 : 400, ['ok' => false, 'errors' => $problems]);
    }

    private function read(ChatIdentity $identity): never
    {
        $since = max(0, self::queryInt($this->request, 'since', 0));
        $limit = max(1, min(200, self::queryInt($this->request, 'limit', 50)));

        $messages = [];
        // Since an id: everything after it, up to the limit (poll again for more).
        // With none: the latest ones.
        $mr = ($since > 0 ? $this->chat->messagesAfter($since, $limit) : $this->chat->messages($limit))->drainTo($this->collector);
        foreach ($mr->isOk() ? $mr->unwrap() : [] as $row) {
            $id = self::mInt($row, 'id', 0);
            if ($id <= $since) {
                continue;
            }
            $isMember = self::mBool($row, 'is_member');
            $nick     = $isMember && self::mStr($row, 'user_display_name', '') !== ''
                ? self::mStr($row, 'user_display_name', '') : self::mStr($row, 'nick', '');
            $type     = self::mStr($row, 'type', 'user');
            $messages[] = [
                'id'       => $id,
                'ts'       => self::mInt($row, 'created_ts', 0),
                'type'     => $type,
                'audience' => match (self::mInt($row, 'audience', 0)) {
                    ChatAudience::MEMBERS => 'members', ChatAudience::STAFF => 'staff', default => 'everyone',
                },
                'nick'     => $nick,
                'member'   => $isMember,
                'mine'     => $isMember && self::mStr($row, 'user_id', '') === $identity->userId,
                // A system line's text is an event (join, kicked, …), not words.
                ($type === 'system' ? 'event' : 'text') => self::mStr($row, 'content', ''),
            ];
        }

        $online = [];
        $or = $this->presence->onlineUsers($this->gate->can(ChatPermission::MODERATE))->drainTo($this->collector);
        foreach ($or->isOk() ? $or->unwrap() : [] as $u) {
            if (self::mInt($u, 'status', ChatPresenceService::STATUS_ACTIVE) === ChatPresenceService::STATUS_ACTIVE) {
                $online[] = ['nick' => self::mStr($u, 'nick', ''), 'member' => self::mBool($u, 'is_member'),
                             'role' => match (self::mInt($u, 'role', 3)) { 1 => 'admin', 2 => 'mod', 3 => 'guest', default => 'member' }];
            }
        }

        $out = [
            'me'       => ['nick' => $identity->nick],
            'room'     => ['topic' => $this->chat->effectiveTopic()],
            'messages' => $messages,
            'last_id'  => $messages === [] ? $since : $messages[count($messages) - 1]['id'],
            'online'   => $online,
        ];
        if (self::queryInt($this->request, 'pm', 0) === 1 && $this->config->allowPm()) {
            $pms = [];
            $ir = $this->pm->inbox($identity->ident)->drainTo($this->collector);
            foreach ($ir->isOk() ? $ir->unwrap() : [] as $r) {
                $pms[] = [
                    'id'       => self::mInt($r, 'id', 0),
                    'ts'       => self::mInt($r, 'created_ts', 0),
                    'from'     => self::mStr($r, 'from_nick', ''),
                    'to'       => self::mStr($r, 'to_nick', ''),
                    'incoming' => self::mBool($r, 'incoming'),
                    'action'   => self::mBool($r, 'action'),
                    'text'     => self::mStr($r, 'content', ''),
                ];
            }
            $this->pm->markRead($identity->ident)->drainTo($this->collector);
            $out['private'] = array_reverse($pms);
        }
        OAuthHttp::json(200, $out);
    }

    /**
     * The POST's fields: a form, or a JSON object.
     *
     * @return array<string,mixed>
     */
    private function input(): array
    {
        if (str_starts_with(strtolower($this->request->contentType() ?? ''), 'application/json')) {
            $raw = (string) file_get_contents('php://input', false, null, 0, self::MAX_BODY);
            $j = json_decode($raw, true);
            if (!is_array($j)) {
                OAuthHttp::json(400, ['error' => 'invalid_request', 'error_description' => 'the body is not a JSON object']);
            }
            /** @var array<string,mixed> $j */
            return $j;
        }
        /** @var array<string,mixed> */
        return $this->request->body()->all();
    }

    private static function unauthorized(string $why): never
    {
        OAuthHttp::json(401, ['error' => 'invalid_token', 'error_description' => $why],
            ['WWW-Authenticate: Bearer realm="chat", scope="chat"']);
    }
}
