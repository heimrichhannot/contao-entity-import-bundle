<?php

/*
 * Copyright (c) 2026 Heimrich & Hannot GmbH
 *
 * @license LGPL-3.0-or-later
 */

namespace HeimrichHannot\EntityImportBundle\Source;

use HeimrichHannot\EntityImportBundle\Exception\SourceException;

/**
 * A source that reads a platform's API with a token or key.
 */
interface ApiSourceInterface extends SourceInterface
{
    /**
     * Asks the API for as little as possible, to find out whether it accepts the credentials.
     *
     * @throws SourceException If the API cannot be read; the code is the HTTP status, 0 if there was no answer
     */
    public function testApi(): void;
}
