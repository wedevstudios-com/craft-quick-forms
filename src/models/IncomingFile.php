<?php

namespace wedevstudios\quickforms\models;

/**
 * A file a visitor sent with a post, before anything has checked it: what the browser said about it, and where PHP
 * put it. Nothing here is trusted: the name and type are the visitor's.
 */
final class IncomingFile implements \JsonSerializable
{
    /**
     * @param string $name The file's name on the visitor's device
     * @param string $path Where PHP keeps it until the request ends
     * @param string $declaredType The media type the browser sent
     * @param int $error One of PHP's `UPLOAD_ERR_*` codes
     */
    public function __construct(
        public readonly string $name,
        public readonly string $path,
        public readonly string $declaredType,
        public readonly int $size,
        public readonly int $error = UPLOAD_ERR_OK,
    ) {
    }

    /** What a post's answers keep of it when they're stored before the file is (the spam folder): its name. */
    public function jsonSerialize(): string
    {
        return $this->name;
    }
}
