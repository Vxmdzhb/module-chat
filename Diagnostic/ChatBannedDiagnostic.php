<?php

declare(strict_types = 1);

namespace AstrX\Chat\Diagnostic;

use AstrX\User\Ban\Ban;
use AstrX\Result\AbstractDiagnostic;
use AstrX\Result\DiagnosticLevel;

/** Identity is banned from the chat. */
final class ChatBannedDiagnostic extends AbstractDiagnostic
{
    public function __construct(string $id, DiagnosticLevel $level, private readonly Ban $ban)
    {
        parent::__construct($id, $level);
    }

    public function ban(): Ban { return $this->ban; }
}
