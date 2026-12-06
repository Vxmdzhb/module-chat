<?php
declare(strict_types=1);

namespace AstrX\Chat\Controller;

use AstrX\Auth\Gate;
use AstrX\Chat\ChatAttachmentRepository;
use AstrX\Chat\ChatAttachmentService;
use AstrX\Chat\ChatConfig;
use AstrX\Http\Request;
use AstrX\Result\DiagnosticsCollector;
use AstrX\Result\Result;
use AstrX\Kernel\AbstractController;
use AstrX\Chat\ChatPermission;

/**
 * Raw chat-attachment endpoint — no template wrapping (page template=0).
 *
 * URL: /chat-file?t=<token>. Looks the attachment up by its random token,
 * confirms the stored file is one we wrote (hex name + .jpg/.png — never a
 * user-supplied path), and streams it with hardened headers:
 *   - Content-Type only ever image/jpeg or image/png (the two we re-encode to)
 *   - X-Content-Type-Options: nosniff  (no MIME sniffing to something runnable)
 *   - Referrer-Policy: no-referrer      (TOR: never leak the page URL)
 * Gated CHAT_VIEW — only chat participants can fetch attachments. exit() after
 * output so ContentManager does not stamp a response code over the image.
 */
final class ChatFileController extends AbstractController
{
    public function __construct(
        DiagnosticsCollector                      $collector,
        private readonly Request                  $request,
        private readonly Gate                     $gate,
        private readonly ChatAttachmentRepository $repo,
        private readonly ChatConfig               $config,
    ) {
        parent::__construct($collector);
    }

    public function handle(): Result
    {
        if ($this->gate->cannot(ChatPermission::VIEW)) {
            return $this->notFound();
        }

        $raw   = $this->request->query()->get('t') ?? '';
        $token = is_scalar($raw) ? (string) $raw : '';
        if (strlen($token) !== 32 || !ctype_xdigit($token)) {
            return $this->notFound();
        }

        $result = $this->repo->findByToken($token);
        $row    = $result->isOk() ? $result->unwrap() : null;
        if (!is_array($row)) {
            return $this->notFound();
        }

        $stored = is_scalar($row['stored_name'] ?? null) ? (string) $row['stored_name'] : '';
        $mime   = is_scalar($row['mime'] ?? null) ? (string) $row['mime'] : '';

        // The name must be exactly what we write (hex + extension), and the type one
        // of those ImageSanitizer produces: jpg/png from re-encoding, and gif/webp
        // kept as they are when metadata stripping is off (to keep animations).
        if (preg_match('/^[a-f0-9]{32}\.(?:jpg|png|gif|webp)$/', $stored) !== 1
            || !in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) {
            return $this->notFound();
        }

        $dir  = $this->config->uploadDir();
        $path = $dir . '/' . $stored;
        if ($dir === '' || !is_file($path)) {
            return $this->notFound();
        }

        // A sealed file (Chat → upload_key) is opened here; without the key,
        // or if it was altered, there is nothing to show.
        $plain = null;
        if (self::mInt($row, 'encrypted', 0) === 1) {
            $key    = $this->config->uploadKey();
            $sealed = @file_get_contents($path);
            $plain  = ($key === null || !is_string($sealed)) ? null : ChatAttachmentService::open($sealed, $key);
            if ($plain === null) {
                return $this->notFound();
            }
        }

        header('Content-Type: ' . $mime);
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header('Cache-Control: private, max-age=86400');
        header('Content-Disposition: inline');
        if ($plain !== null) {
            echo $plain;
        } else {
            readfile($path);
        }
        exit;
    }
}
