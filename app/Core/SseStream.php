<?php

declare(strict_types=1);

namespace App\Core;

use App\Support\JsonHelper;

final class SseStream
{
    private bool $started = false;
    private readonly bool $emitHeaders;
    /** @var callable(string): void */
    private $writer;

    /**
     * @param (callable(string): void)|null $writer 测试时可注入输出捕获器以避免直接 echo
     */
    public function __construct(?callable $writer = null, ?bool $emitHeaders = null)
    {
        $this->emitHeaders = $emitHeaders ?? ($writer === null);
        $this->writer = $writer ?? static function (string $chunk): void {
            echo $chunk;
            if (ob_get_level() > 0) {
                @ob_flush();
            }
            flush();
        };
    }

    public function begin(): void
    {
        if ($this->started) {
            return;
        }

        ignore_user_abort(true);

        if ($this->emitHeaders) {
            @ini_set('zlib.output_compression', '0');
            while (ob_get_level() > 0) {
                @ob_end_clean();
            }
            @ob_implicit_flush(true);

            if (!headers_sent()) {
                http_response_code(200);
                header('Content-Type: text/event-stream; charset=utf-8');
                header('Cache-Control: no-cache, no-transform');
                header('Connection: keep-alive');
                header('X-Accel-Buffering: no');
            }
        }

        $this->started = true;
    }

    public function event(string $event, mixed $data, ?string $id = null): void
    {
        if (!$this->started) {
            $this->begin();
        }

        $payload = is_string($data) ? $data : JsonHelper::encode($data);
        $lines = [];
        if ($id !== null && $id !== '') {
            $lines[] = 'id: ' . str_replace(["\r", "\n"], '', $id);
        }
        $lines[] = 'event: ' . str_replace(["\r", "\n"], '', $event);

        $dataLines = preg_split("/\r\n|\n|\r/", $payload) ?: [''];
        foreach ($dataLines as $line) {
            $lines[] = 'data: ' . $line;
        }

        ($this->writer)(implode("\n", $lines) . "\n\n");
    }

    public function heartbeat(string $comment = 'ping'): void
    {
        if (!$this->started) {
            $this->begin();
        }

        $safeComment = str_replace(["\r", "\n"], '', $comment);
        ($this->writer)(": {$safeComment}\n\n");
    }

    public function isAborted(): bool
    {
        return connection_aborted() !== 0;
    }
}
