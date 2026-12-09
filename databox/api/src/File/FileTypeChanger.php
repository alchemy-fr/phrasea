<?php

declare(strict_types=1);

namespace App\File;

use App\Entity\Core\File;
use Symfony\Component\Mime\MimeTypes;

/**
 * Gives a file another MIME type, with the extension of this type in its extension and its
 * original name, so that its name never contradicts its type. The storage path is kept.
 */
final class FileTypeChanger
{
    public static function changeType(File $file, string $type): void
    {
        $file->setType($type);

        $extension = new MimeTypes()->getExtensions($type)[0] ?? null;
        if (null === $extension) {
            return;
        }

        $file->setExtension($extension);
        if (null !== $file->getOriginalName()) {
            $file->setOriginalName(self::replaceExtension($file->getOriginalName(), $extension));
        }
    }

    private static function replaceExtension(string $name, string $extension): string
    {
        $current = pathinfo($name, PATHINFO_EXTENSION);
        $base = '' !== $current ? substr($name, 0, -strlen($current) - 1) : $name;

        return $base.'.'.$extension;
    }
}
