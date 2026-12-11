<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\ImageBundle\Model;

use ChamberOrchestra\ImageBundle\Binary\FileBinaryInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Serves a source file and keeps its binary referenced, so a temporary file is deleted only after
 * the response itself is gone (i.e. after it has been sent), never before.
 */
class SourceFileResponse extends BinaryFileResponse
{
    public function __construct(private readonly FileBinaryInterface $owner)
    {
        parent::__construct($owner->getPath());
    }

    public function getOwner(): FileBinaryInterface
    {
        return $this->owner;
    }
}
