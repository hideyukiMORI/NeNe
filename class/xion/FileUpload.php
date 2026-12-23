<?php

declare(strict_types=1);

namespace Nene\Xion;

/**
 * Safe wrapper for a single uploaded file ($_FILES entry).
 *
 * Validates MIME type and size, then moves the file to a destination
 * directory. Throws HttpTermination on validation failure so controllers
 * stay thin.
 *
 * Usage in a controller:
 *
 *   $upload = FileUpload::require('avatar');           // 400 if missing
 *   $upload->validateSize(2 * 1024 * 1024)            // 413 if > 2 MB
 *           ->validateMime(['image/jpeg', 'image/png']); // 415 if wrong type
 *   $filename = $upload->moveTo('/var/uploads/avatars');
 */
final class FileUpload
{
    /**
     * Extension written for each detected MIME type. Types not listed here
     * are stored without an extension.
     *
     * @var array<string,string>
     */
    private const EXTENSION_BY_MIME = [
        'image/jpeg'         => 'jpg',
        'image/png'          => 'png',
        'image/gif'          => 'gif',
        'image/webp'         => 'webp',
        'image/avif'         => 'avif',
        'application/pdf'    => 'pdf',
        'text/plain'         => 'txt',
        'text/csv'           => 'csv',
        'application/json'   => 'json',
        'application/zip'    => 'zip',
        'application/gzip'   => 'gz',
        'audio/mpeg'         => 'mp3',
        'video/mp4'          => 'mp4',
    ];

    private function __construct(
        private readonly string $originalName,
        private readonly string $tmpPath,
        private readonly int    $size,
        private readonly string $mimeType,
    ) {
    }

    /**
     * Load an uploaded file from $_FILES, throwing 400 if absent or invalid.
     *
     * @param string $field   The $_FILES key.
     * @param array<string,mixed>|null $files Injectable for tests (defaults to $_FILES).
     * @throws HttpTermination 400 if the field is missing or upload failed.
     */
    public static function require(string $field, ?array $files = null): self
    {
        $files ??= $_FILES;

        if (!isset($files[$field]) || ($files[$field]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            throw new HttpTermination(
                JsonResponder::responseArray((new ApiResponse())->failure('UPLOAD-FILE-REQUIRED'))
            );
        }

        $entry = $files[$field];
        $error = (int) ($entry['error'] ?? UPLOAD_ERR_OK);

        if ($error !== UPLOAD_ERR_OK) {
            throw new HttpTermination(
                JsonResponder::responseArray((new ApiResponse())->failure('UPLOAD-FILE-REQUIRED'))
            );
        }

        $tmpPath = (string) ($entry['tmp_name'] ?? '');
        // Detect MIME from the actual file bytes (not the client-supplied value)
        $finfo    = new \finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($tmpPath);
        if ($mimeType === false) {
            // Never fall back to the client-supplied type: it is forgeable.
            // An undetectable file is treated as opaque bytes, which validateMime()
            // rejects unless the caller explicitly allows application/octet-stream.
            $mimeType = 'application/octet-stream';
        }

        return new self(
            originalName: basename((string) ($entry['name'] ?? '')),
            tmpPath:      $tmpPath,
            size:         (int) ($entry['size'] ?? 0),
            mimeType:     $mimeType,
        );
    }

    /**
     * Load an uploaded file, returning null if absent.
     *
     * @param string $field
     * @param array<string,mixed>|null $files Injectable for tests.
     */
    public static function load(string $field, ?array $files = null): ?self
    {
        $files ??= $_FILES;
        if (!isset($files[$field]) || ($files[$field]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        return self::require($field, $files);
    }

    /**
     * Validate the file size; throw 413 if exceeded.
     *
     * @param int $maxBytes Maximum allowed size in bytes.
     * @return $this For fluent chaining.
     */
    public function validateSize(int $maxBytes): static
    {
        if ($this->size > $maxBytes) {
            throw new HttpTermination(
                JsonResponder::responseArray((new ApiResponse())->failure('UPLOAD-TOO-LARGE'))
            );
        }
        return $this;
    }

    /**
     * Validate the detected MIME type; throw 415 if not allowed.
     *
     * @param string[] $allowed Permitted MIME types (e.g. ['image/jpeg', 'image/png']).
     * @return $this For fluent chaining.
     */
    public function validateMime(array $allowed): static
    {
        if (!in_array($this->mimeType, $allowed, true)) {
            throw new HttpTermination(
                JsonResponder::responseArray((new ApiResponse())->failure('UPLOAD-MIME-REJECTED'))
            );
        }
        return $this;
    }

    /**
     * Move the uploaded file to a destination directory.
     *
     * Generates a random filename to prevent collisions and path traversal.
     * The extension is derived from the detected MIME type, never from the
     * client-supplied filename: a PNG uploaded as "x.php" is stored as
     * "<hex>.png". MIME types without a known extension are stored without one.
     *
     * @param string      $destDir  Destination directory (must exist).
     * @param string|null $filename Server-chosen filename to use instead of the generated
     *                              one. Never pass a client-supplied name. Only the
     *                              basename is used.
     * @return string The full path to the moved file.
     * @throws \RuntimeException If the file could not be moved.
     */
    public function moveTo(string $destDir, ?string $filename = null): string
    {
        if ($filename === null) {
            $ext      = $this->extension();
            $filename = bin2hex(random_bytes(16)) . ($ext !== '' ? '.' . $ext : '');
        } else {
            $filename = basename($filename);
        }
        $destPath = rtrim($destDir, '/') . '/' . $filename;
        // In a real request, use move_uploaded_file(). In tests, rename() is used.
        $moved = is_uploaded_file($this->tmpPath)
            ? move_uploaded_file($this->tmpPath, $destPath)
            : @rename($this->tmpPath, $destPath);
        if (!$moved) {
            throw new \RuntimeException('Could not move the uploaded file.');
        }
        return $destPath;
    }

    /**
     * Extension for the detected MIME type, or '' when the type has no known extension.
     */
    public function extension(): string
    {
        return self::EXTENSION_BY_MIME[$this->mimeType] ?? '';
    }

    public function originalName(): string
    {
        return $this->originalName;
    }
    public function tmpPath(): string
    {
        return $this->tmpPath;
    }
    public function size(): int
    {
        return $this->size;
    }
    public function mimeType(): string
    {
        return $this->mimeType;
    }
}
