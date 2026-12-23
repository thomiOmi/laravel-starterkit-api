<?php

declare(strict_types=1);

namespace Modules\Media\Support\Detection;

/**
 * Single source of truth for file-type policy tables.
 *
 * Holds the MIME denylist, the extension-to-MIME aliases accepted on top of
 * Symfony's map, the default disallowed file extensions, and the document
 * MIME classification. Behavior lives in MediaMimeType, DisallowedExtensions,
 * and MediaType; keeping the data here means one edit updates every consumer
 * and the shipped config at once.
 */
final class FileTypeRegistry
{
    /**
     * Extension to detected-MIME pairs accepted on top of Symfony's map.
     *
     * @var array<string, list<string>>
     */
    public const array EXTENSION_MIME_ALIASES = [
        'md'  => ['text/plain'],
        'wmv' => ['video/x-ms-asf'],
    ];

    /**
     * Content MIMEs that are never accepted regardless of extension.
     *
     * SVG is blocked because it can embed scripts; executable and markup
     * types are blocked even when the file extension looks innocent.
     *
     * @var array<int, string>
     */
    public const array BLOCKED_MIMES = [
        'application/x-php',
        'application/php',
        'text/x-php',
        'text/php',
        'application/x-sh',
        'application/x-bash',
        'text/x-shellscript',
        'application/x-msdownload',
        'application/x-ms-dos-executable',
        'application/vnd.microsoft.portable-executable',
        'application/x-phar',
        'text/html',
        'application/xhtml+xml',
        'application/xml',
        'text/xml',
        'application/javascript',
        'text/javascript',
        'application/x-javascript',
        'image/svg+xml',
    ];

    /**
     * Default extensions rejected anywhere in a file name.
     *
     * @var array<int, string>
     */
    public const array DEFAULT_DISALLOWED_EXTENSIONS = [
        'php', 'php3', 'php4', 'php5', 'php6', 'php7', 'php8',
        'phtml', 'phtm', 'pht', 'phps', 'phar',
        'shtml', 'shtm', 'stm',
        'htaccess', 'htpasswd',
        'cgi', 'pl', 'asp', 'aspx', 'jsp', 'jspx',
        'exe', 'msi', 'com', 'bat', 'cmd', 'sh', 'dll',
        'js', 'html', 'htm', 'xhtml', 'svg',
    ];

    /**
     * MIME types classified as documents by MediaType.
     *
     * Covers PDF, legacy and ZIP-based Office/OpenDocument files, RTF, plain
     * text, and CSV.
     *
     * @var array<int, string>
     */
    public const array DOCUMENT_MIMES = [
        'application/pdf',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', // @pest-ignore-profanity
        'application/vnd.ms-powerpoint',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'application/vnd.oasis.opendocument.text',
        'application/vnd.oasis.opendocument.spreadsheet',
        'application/vnd.oasis.opendocument.presentation',
        'application/x-ole-storage',
        'application/rtf',
        'text/rtf',
        'text/plain',
        'text/csv',
    ];
}
