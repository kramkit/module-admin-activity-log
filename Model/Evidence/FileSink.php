<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Evidence;

use Magento\Framework\App\Filesystem\DirectoryList;

/** Receipts are immutable files on a host-provisioned independent filesystem. */
class FileSink
{
    private const MAX_RECEIPT_BYTES = 8192;

    public function __construct(private readonly DirectoryList $directories)
    {
    }

    public function open(string $configuredDirectory): array
    {
        $root = realpath($this->directories->getRoot());
        $directory = str_starts_with($configuredDirectory, '/') ? realpath($configuredDirectory) : false;
        if ($directory === false || $root === false || $directory === '/' || $directory === $root
            || str_starts_with($directory, $root . '/')
            || str_starts_with($root, $directory . '/')
            || !is_dir($directory)
            || (@fileperms($directory) & 0022) !== 0
        ) {
            throw new SinkException(SinkException::UNAVAILABLE);
        }
        $marker = $this->readFile($directory . '/.kramkit-evidence-sink', false);
        if ($marker === null || !preg_match('/^kramkit-admin-activity-evidence-v1 ([a-f0-9]{32})\n\z/', $marker, $matches)) {
            throw new SinkException(SinkException::UNAVAILABLE);
        }
        return [$directory, $matches[1]];
    }

    public function read(string $directory, string $streamId, int $sequence, bool $required): ?array
    {
        $receipt = $this->readFile($this->receiptPath($directory, $sequence), $required);
        if ($receipt === null) {
            return null;
        }
        try {
            $document = json_decode($receipt, true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($document)
                || ($document['stream_id'] ?? null) !== $streamId
                || ($document['sequence'] ?? null) !== $sequence
                || !is_array($document['event'] ?? null)
                || !is_int($document['event']['event_id'] ?? null)
                || !is_string($document['digest'] ?? null)
                || !array_key_exists('previous_digest', $document)
                || $this->encode($document['stream_id'], $document['sequence'], $document['previous_digest'], $document['event']) !== $receipt
            ) {
                throw new SinkException(SinkException::INTEGRITY_ERROR);
            }
            return $document;
        } catch (\JsonException | \TypeError) {
            throw new SinkException(SinkException::INTEGRITY_ERROR);
        }
    }

    public function write(string $directory, string $streamId, int $sequence, ?string $previous, array $event): array
    {
        $document = $this->encode($streamId, $sequence, $previous, $event);
        $temporary = $directory . '/.pending-' . bin2hex(random_bytes(12));
        $handle = @fopen($temporary, 'xb');
        if ($handle === false) {
            throw new SinkException(SinkException::UNAVAILABLE);
        }
        try {
            if (!@chmod($temporary, 0600) || @fwrite($handle, $document) !== strlen($document)
                || !@fflush($handle) || !@fsync($handle)
            ) {
                throw new SinkException(SinkException::UNAVAILABLE);
            }
            if (!@link($temporary, $this->receiptPath($directory, $sequence))) {
                throw new SinkException(SinkException::UNAVAILABLE);
            }
        } finally {
            fclose($handle);
            @unlink($temporary);
        }
        $receipt = $this->read($directory, $streamId, $sequence, true);
        if ($receipt['event'] !== $event || $receipt['previous_digest'] !== $previous) {
            throw new SinkException(SinkException::INTEGRITY_ERROR);
        }

        return $receipt;
    }

    public function syncDirectory(string $directory): void
    {
        $handle = @fopen($directory, 'r');
        if ($handle === false) {
            throw new SinkException(SinkException::UNAVAILABLE);
        }
        try {
            if (!@fsync($handle)) {
                throw new SinkException(SinkException::UNAVAILABLE);
            }
        } finally {
            fclose($handle);
        }
    }

    private function encode(string $streamId, int $sequence, ?string $previous, array $event): string
    {
        $body = ['stream_id' => $streamId, 'sequence' => $sequence, 'previous_digest' => $previous, 'event' => $event];
        $body['digest'] = hash('sha256', json_encode($body, JSON_THROW_ON_ERROR));
        return json_encode($body, JSON_THROW_ON_ERROR) . "\n";
    }

    private function receiptPath(string $directory, int $sequence): string
    {
        return $directory . '/' . sprintf('%020d.json', $sequence);
    }

    private function readFile(string $path, bool $required): ?string
    {
        clearstatcache(true, $path);
        if (is_link($path)) {
            throw new SinkException(SinkException::INTEGRITY_ERROR);
        }
        if (!is_file($path)) {
            if ($required || file_exists($path)) {
                throw new SinkException(SinkException::INTEGRITY_ERROR);
            }
            return null;
        }
        $body = @file_get_contents($path, false, null, 0, self::MAX_RECEIPT_BYTES + 1);
        if ($body === false) {
            throw new SinkException(SinkException::UNAVAILABLE);
        }
        if (strlen($body) > self::MAX_RECEIPT_BYTES) {
            throw new SinkException(SinkException::INTEGRITY_ERROR);
        }
        return $body;
    }
}
