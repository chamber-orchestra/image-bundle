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
 * The source image exceeds the configured byte, pixel or frame limit (raised before it is decoded).
 */
class SourceLimitExceededException extends RuntimeException
{
}
