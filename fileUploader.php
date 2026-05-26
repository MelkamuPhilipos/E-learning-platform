<?php

namespace Utils;

class FileUploader {

    /**
     * Upload a file securely
     *
     * @param array  $file       $_FILES['field'] array
     * @param string $destDir    Subdirectory under UPLOAD_PATH  e.g. 'videos'
     * @param array  $allowed    Allowed MIME types
     * @param int    $maxBytes   Max file size in bytes
     * @return array ['path' => relative path, 'url' => public URL]
     */
    public static function upload(
        array  $file,
        string $destDir,
        array  $allowed,
        int    $maxBytes
    ): array {
        // Basic upload error check
        if ($file['error'] !== UPLOAD_ERR_OK) {
            throw new \RuntimeException('Upload error code: ' . $file['error']);
        }

        // Size check
        if ($file['size'] > $maxBytes) {
            $mb = round($maxBytes / 1024 / 1024);
            throw new \RuntimeException("File exceeds maximum size of {$mb}MB.");
        }

        // MIME type check using finfo (NOT user-supplied type)
        $finfo    = new \finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($file['tmp_name']);
        if (!in_array($mimeType, $allowed, true)) {
            throw new \RuntimeException("File type '$mimeType' is not allowed.");
        }

        // Generate a safe unique filename
        $ext      = self::safeExtension($mimeType);
        $filename = bin2hex(random_bytes(16)) . '.' . $ext;

        // Create destination
        $fullDir = UPLOAD_PATH . '/' . ltrim($destDir, '/');
        if (!is_dir($fullDir)) {
            mkdir($fullDir, 0750, true);
        }

        $destPath = $fullDir . '/' . $filename;

        if (!move_uploaded_file($file['tmp_name'], $destPath)) {
            throw new \RuntimeException('Failed to move uploaded file.');
        }

        $relativePath = $destDir . '/' . $filename;
        $url          = (CDN_URL ?: APP_URL . '/uploads') . '/' . $relativePath;

        return ['path' => $relativePath, 'url' => $url];
    }

    /**
     * Delete a previously uploaded file
     */
    public static function delete(string $relativePath): bool {
        $fullPath = UPLOAD_PATH . '/' . ltrim($relativePath, '/');
        if (file_exists($fullPath)) {
            return unlink($fullPath);
        }
        return false;
    }

    /**
     * Map MIME type to a safe extension
     */
    private static function safeExtension(string $mime): string {
        $map = [
            'video/mp4'                   => 'mp4',
            'video/webm'                  => 'webm',
            'video/ogg'                   => 'ogv',
            'image/jpeg'                  => 'jpg',
            'image/png'                   => 'png',
            'image/gif'                   => 'gif',
            'image/webp'                  => 'webp',
            'application/pdf'             => 'pdf',
            'application/msword'          => 'doc',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
            'application/zip'             => 'zip',
        ];
        return $map[$mime] ?? 'bin';
    }
}