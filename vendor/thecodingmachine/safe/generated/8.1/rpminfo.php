<?php

namespace PoliteReminder\Vendor\Safe;

use PoliteReminder\Vendor\Safe\Exceptions\RpminfoException;
/**
 * @param int $tag
 * @throws RpminfoException
 *
 */
function rpmaddtag(int $tag): void
{
    error_clear_last();
    $safeResult = \rpmaddtag($tag);
    if ($safeResult === \false) {
        throw RpminfoException::createFromPhpError();
    }
}
