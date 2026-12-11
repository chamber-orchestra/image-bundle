<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\ImageBundle\Exception;

/**
 * The source image is not in an allowed format (decided by its signature, before it is decoded).
 */
class UnsupportedSourceFormatException extends RuntimeException
{
}
