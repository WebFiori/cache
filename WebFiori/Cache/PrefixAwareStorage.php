<?php

/**
 * This file is licensed under MIT License.
 *
 * Copyright (c) 2024 WebFiori Framework
 *
 * For more information on the license, please visit:
 * https://github.com/WebFiori/.github/blob/main/LICENSE
 *
 */
namespace WebFiori\Cache;

/**
 * Storage drivers that need the prefix separately when deleting an item.
 */
interface PrefixAwareStorage extends Storage {
    /**
     * Removes the same item that readItem($key, $prefix) would return.
     */
    public function deleteWithPrefix(string $key, ?string $prefix): void;
}
