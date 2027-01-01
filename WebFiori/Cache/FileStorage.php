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

use WebFiori\Cache\Exceptions\CacheException;
use WebFiori\Cache\Exceptions\CacheStorageException;

/**
 * File based cache storage engine.
 */
class FileStorage implements PrefixAwareStorage {
    private $cacheDir;
    private $data;

    /**
     * Creates new instance of the class.
     *
     * The default location for cache files will be in [APP_PATH]/sto/cache.
     * To use a custom path, the developer can define the constant CACHE_PATH.
     * 
     * @param string $storagePath The location at which cache items will be
     * stored at.
     * @throws CacheStorageException If the storage path is invalid
     */
    public function __construct(string $storagePath) {
        $this->setPath($storagePath);
    }

    /**
     * Removes an item from the cache.
     *
     * @param string $key The key of the item.
     * @throws CacheStorageException If file deletion fails
     */
    public function delete(string $key) {
        $this->deleteWithPrefix($key, null);
    }

    public function deleteWithPrefix(string $key, ?string $prefix): void {
        $filePath = $this->buildFilePath($key, $prefix);

        if (file_exists($filePath)) {
            if (!unlink($filePath)) {
                throw new CacheStorageException("Failed to delete cache file: {$filePath}");
            }
        }
    }

    /**
     * Removes all cached items.
     * 
     * @param string|null $prefix An optional prefix. If provided, the method will
     * only delete the items which has given prefix.
     * @throws CacheStorageException If flush operation fails
     */
    public function flush(?string $prefix) {
        $files = glob($this->cacheDir.DIRECTORY_SEPARATOR.$prefix.'*.cache');

        foreach ($files as $file) {
            if (!unlink($file)) {
                throw new CacheStorageException("Failed to delete cache file during flush: {$file}");
            }
        }
    }

    /**
     * Returns a string that represents the path to the folder which is used to
     * create cache files.
     *
     * @return string A string that represents the path to the folder which is used to
     * create cache files.
     */
    public function getPath() : string {
        return $this->cacheDir;
    }

    /**
     * Checks if an item exist in the cache.
     * @param string $key The value of item key.
     *
     * @return bool Returns true if given
     * key exist in the cache and not yet expired.
     */
    public function has(string $key, ?string $prefix): bool {
        return $this->readItem($key, $prefix) !== null;
    }

    /**
     * Removes all expired items from the cache directory.
     *
     * Scans all .cache files, reads their expiry timestamp, and deletes
     * any that have expired. This prevents stale files from accumulating
     * on disk when items are never read after expiration.
     *
     * @return int The number of expired items that were removed.
     */
    public function purgeExpired(): int {
        $removed = 0;
        $files = glob($this->cacheDir.DIRECTORY_SEPARATOR.'*.cache');

        if ($files === false) {
            return 0;
        }

        $now = time();

        foreach ($files as $file) {
            $content = @file_get_contents($file);

            if ($content === false) {
                continue;
            }

            $data = @unserialize($content);

            if ($data === false || !isset($data['expires'])) {
                // Corrupted file, remove it
                @unlink($file);
                $removed++;
                continue;
            }

            if ($now > $data['expires']) {
                if (@unlink($file)) {
                    $removed++;
                }
            }
        }

        return $removed;
    }

    /**
     * Reads and returns the data stored in cache item given its key.
     *
     * @param string $key The key of the item.
     *
     * @return mixed|null If cache item is not expired, its data is returned. Other than
     * that, null is returned.
     * @throws CacheStorageException If reading fails
     */
    public function read(string $key, ?string $prefix) {
        $item = $this->readItem($key, $prefix);

        if ($item !== null) {
            try {
                return $item->getDataDecrypted();
            } catch (CacheException $e) {
                // If decryption fails, delete the corrupted item and return null
                $this->deleteWithPrefix($key, $prefix);

                return null;
            }
        }

        return null;
    }

    /**
     * Reads cache item as an object given its key.
     *
     * @param string $key The unique identifier of the item.
     *
     * @return Item|null If cache item exist and is not expired,
     * an object of type 'Item' is returned. Other than
     * that, null is returned.
     * @throws CacheStorageException If reading fails
     */
    public function readItem(string $key, ?string $prefix) {
        $this->initData($key, $prefix);
        $now = time();

        if ($now > $this->data['expires']) {
            $this->deleteWithPrefix($key, $prefix);

            return null;
        }

        // Use KeyManager for encryption key
        $secretKey = KeyManager::getEncryptionKey();
        $encryptionEnabled = $secretKey !== null;

        // Create item with the stored encrypted/serialized data
        $item = new Item($key, $this->data['data'], $this->data['ttl'], $secretKey ?? '');
        $item->setCreatedAt($this->data['created_at']);
        $item->setPrefix($prefix ?? '');

        // Configure encryption based on what was stored
        $wasEncrypted = $this->data['encrypted'] ?? true;

        if (!$wasEncrypted || !$encryptionEnabled) {
            $config = new SecurityConfig();
            $config->setEncryptionEnabled(false);
            $item->setSecurityConfig($config);
        }

        // Mark data as encrypted only if it was actually encrypted when stored
        $item->setDataIsEncrypted($wasEncrypted);

        // Mark that this data came from storage
        $item->setDataFromStorage(true);

        return $item;
    }

    /**
     * Sets the path to the folder which is used to create cache files.
     *
     * @param string $path
     * 
     * @throws CacheStorageException If the path is invalid or not writable
     */
    public function setPath(string $path) {
        if (empty(trim($path))) {
            throw new CacheStorageException("Cache path cannot be empty");
        }

        // Check if path exists and is writable, or if parent directory is writable for creation
        if (file_exists($path)) {
            if (!is_dir($path)) {
                throw new CacheStorageException("Cache path exists but is not a directory: {$path}");
            }

            if (!is_writable($path)) {
                throw new CacheStorageException("Cache path is not writable: {$path}");
            }
        } else {
            $parentDir = dirname($path);

            if (!is_writable($parentDir)) {
                throw new CacheStorageException("Cannot create cache directory, parent directory is not writable: {$parentDir}");
            }
        }

        $this->cacheDir = $path;
    }

    /**
     * Store an item into the cache.
     *
     * @param Item $item An item that will be added to the cache.
     * @throws CacheStorageException If storage operations fail
     */
    public function store(Item $item) {
        if ($item->getTTL() > 0) {
            $securityConfig = $item->getSecurityConfig();
            $filePath = $this->buildFilePath($item->getKey(), $item->getPrefix());
            $encryptedData = $item->getDataEncrypted();
            $storageFolder = $this->getPath();

            if (!is_dir($storageFolder) && !mkdir($storageFolder, $securityConfig->getDirectoryPermissions(), true)) {
                throw new CacheStorageException("Failed to create cache directory: '{$storageFolder}'");
            }

            // Create temporary file for atomic write
            $tempFile = $filePath.'.tmp';
            $dataSer = serialize([
                'data' => $encryptedData,
                'created_at' => time(),
                'ttl' => $item->getTTL(),
                'expires' => $item->getExpiryTime(),
                'key' => $item->getKey(),
                'encrypted' => $securityConfig->isEncryptionEnabled()
            ]);

            set_error_handler(function (int $errno, string $errstr) use ($tempFile) {
                throw new CacheStorageException("Failed to write cache file: {$tempFile}");
            });

            try {
                $written = file_put_contents($tempFile, $dataSer, LOCK_EX);
            } finally {
                restore_error_handler();
            }

            if ($written === false) {
                throw new CacheStorageException("Failed to write cache file: {$tempFile}");
            }

            // Set restrictive permissions and atomic rename
            if (!chmod($tempFile, $securityConfig->getFilePermissions())) {
                unlink($tempFile);
                throw new CacheStorageException("Failed to set permissions on cache file: {$tempFile}");
            }

            if (!rename($tempFile, $filePath)) {
                unlink($tempFile);
                throw new CacheStorageException("Failed to create cache file: {$filePath}");
            }
        }
    }

    private function buildFilePath(string $key, ?string $prefix): string {
        $prefix = $prefix ?? '';

        if (strpbrk($prefix, '/\\') !== false) {
            throw new CacheStorageException('Cache file prefixes cannot contain directory separators.');
        }

        return $this->getPath().DIRECTORY_SEPARATOR.$prefix.md5($key).'.cache';
    }

    /**
     * Initializes data for a cache item.
     * 
     * @param string $key The cache key
     * @param string $prefix The key prefix
     * @throws CacheStorageException If file reading or unserialization fails
     */
    private function initData(string $key, ?string $prefix) {
        $filePath = $this->buildFilePath($key, $prefix);

        if (!file_exists($filePath)) {
            $this->data = [
                'expires' => 0,
                'ttl' => 0,
                'data' => null,
                'created_at' => 0,
                'key' => '',
                'encrypted' => true // Default to encrypted for backward compatibility
            ];

            return ;
        }

        $content = file_get_contents($filePath);

        if ($content === false) {
            throw new CacheStorageException("Failed to read cache file: {$filePath}");
        }

        try {
            $this->data = @unserialize($content);

            if ($this->data === false) {
                throw new CacheStorageException("Failed to unserialize cache data from: {$filePath}");
            }
        } catch (Error | Exception $e) {
            throw new CacheStorageException("Failed to unserialize cache data from: {$filePath}");
        }

        // Handle backward compatibility - if 'encrypted' field doesn't exist, assume encrypted
        if (!isset($this->data['encrypted'])) {
            $this->data['encrypted'] = true;
        }
    }
}
