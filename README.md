# astrx/module-chat

No-JavaScript chat: rooms, private messages, attachments, moderation — the **Chat** module of [AstrX](https://github.com/Vxmdzhb/astrx).

![The chat](docs/screenshot.png)

- Module key: `chat` (switch it on in the site's `resources/config/Modules.config.php`)
- Pages: `admin_chat_filters`, `admin_config_chat`, `chat_admin`, `chat`, `chat_api`, `chat_file`, `chat_help`, `chat_login`, `chat_pm`, `chat_settings`, `chat_stream`, `chat_users`, `chat_wait`
- Requires: `astrx/auth`, `astrx/captcha`, `astrx/cms`, `astrx/config`, `astrx/csrf`, `astrx/http`, `astrx/i18n`, `astrx/image`, `astrx/kernel`, `astrx/module`, `astrx/result`, `astrx/routing`, `astrx/session`, `astrx/support`, `astrx/template`

It ships its own templates, catalogs (en, it), default configuration and SQL in
`resources/`; the site overrides any of them from its own `resources/`.

## Bots and apps

`/chat-api` lets a bot read and write as a member, with a token in an
`Authorization: Bearer` header: an OAuth access token the member granted the
`chat` scope (they allow the app on the site's consent page and can revoke it
under User → Apps), or one of their API keys. Cookies are not accepted. The
room's rules hold as for anyone: bans, kicks, mutes, the flood limit, filters,
the censor, audiences, and who takes private messages.

```sh
# the latest messages, who is online, and private messages (marked read)
curl -H "Authorization: Bearer $TOKEN" 'https://site/en/chat-api?pm=1'
# what came after message 120, at most 100 (poll again from last_id)
curl -H "Authorization: Bearer $TOKEN" 'https://site/en/chat-api?since=120&limit=100'
# say something; to=<nick> makes it private; audience=members|staff
curl -H "Authorization: Bearer $TOKEN" -d 'text=hello' https://site/en/chat-api
```

Answers are JSON. A refused post says why: `{"ok":false,"errors":[{"id":
"astrx.chat/flood","message":"…"}]}`, with 429 for the flood limit and a mute.

## For the room

- **Members only, staff only.** "Send to" also offers *Members only* `[M]`
  and, to staff, *Staff only* `[S]`; nobody outside them sees those messages.
- **Who may send me private messages**: everyone, members, staff, or nobody
  (staff always may), in each participant's settings.
- **Sounds**, in the settings: for private messages, for those and one's
  name, or for every message. The pane plays them without JavaScript; browsers
  that block sound a page starts (Tor Browser, by default) stay quiet.
- **Classes on every message**, for themes and members' CSS: `chat-say` or
  `chat-action`, `chat-from-member` or `chat-from-guest`, `chat-role-admin`,
  `-mod`, `-member` or `-guest`, `chat-own`, `chat-mention` (it names the
  viewer), `chat-aud-members`, `chat-aud-staff`; private ones `chat-pm-in` or
  `chat-pm-out`.
- **When a stay ends** (left, away too long, kicked) the message pane says so
  once and stops reloading.
- **Images sealed on disk**: with `upload_key` set (64 hex characters) new
  attachments are encrypted before they are written, and opened as they are
  served.
- Admin → Chat: who may attach images (nobody, staff, members, everyone), and
  whether moderators and admins can be ignored.

AstrX isn't on Packagist and doesn't tag versions: you install from each
repository's `main`, and your `composer.lock` pins the exact commit. Tell
Composer where to find the package and the AstrX packages it depends on:

```json
{
    "minimum-stability": "dev",
    "prefer-stable": true,
    "repositories": [
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/module-chat" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/result" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/support" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/config" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/auth" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/api" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/http" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/i18n" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/session" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/kernel" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/routing" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/template" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/captcha" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/csrf" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/error-handler" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/identicon" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/image" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/mail" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/injector" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/module" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/pagination" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/cms" }
    ]
}
```

Then:

```sh
composer require astrx/module-chat:dev-main
```

After that, list `AstrX\Chat\ChatModule::class` in the
site's `ApplicationModules::INSTALLED` and run the installer to create its
tables. See [modules](https://github.com/Vxmdzhb/astrx/blob/main/docs/MODULES.md).

Issues and pull requests are welcome here. [AstrX](https://github.com/Vxmdzhb/astrx)
is the site that puts all the packages together.

## License

Released under the [Do Whatever License](LICENSE), with a code of conduct
in the same spirit: [CODE_OF_CONDUCT](CODE_OF_CONDUCT).
