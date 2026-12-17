<?php

/*
 * Copyright (c) 2026 Heimrich & Hannot GmbH
 *
 * @license LGPL-3.0-or-later
 */

namespace HeimrichHannot\EntityImportBundle\Exception;

/**
 * The data of an import source could not be read. Sources throw it from getMappedData() instead of returning no items,
 * so the importer neither reports a success nor deletes the existing records. The message is shown in the back end,
 * logged and mailed, so it must not contain credentials.
 */
class SourceException extends \RuntimeException
{
}
