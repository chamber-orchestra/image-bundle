<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\ImageBundle\Model;

/**
 * A file binary that owns a temporary file: the file is removed when the last reference to the
 * object goes away (after generation, after a decode failure, or after the response that serves
 * it has been destroyed, see SourceFileResponse).
 */
final readonly class TemporaryFileBinary extends FileBinary
{
    public function __destruct()
    {
        if (\is_file($this->path)) {
            @\unlink($this->path);
        }
    }
}
