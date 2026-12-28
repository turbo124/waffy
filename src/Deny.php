<?php

declare(strict_types=1);

namespace Turbo124\Waffy;

use Closure;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class Deny
{
    public function __construct(
        private string $path = '/etc/nginx/blacklist/denylist.conf',
        private readonly bool $drop = false,
        private readonly ?Closure $reload = null,
    ) {
    }

    public function getDenyPath(): string
    {
        return $this->path;
    }

    public function setDenyPath(string $path): self
    {
        $this->path = $path;

        return $this;
    }

    /** @return list<string> Raw configuration lines, including line endings. */
    public function getDenyList(): array
    {
        if (!file_exists($this->path)) {
            return [];
        }

        $lines = @file($this->path);
        if ($lines === false) {
            throw new RuntimeException("Cannot read $this->path");
        }

        return $lines;
    }

    public function addDeny(string $ip): bool
    {
        return $this->update(Address::normalize($ip), true);
    }

    public function removeDeny(string $ip): bool
    {
        return $this->update(Address::normalize($ip), false);
    }

    public function clearDenyList(): bool
    {
        return $this->update(null, false);
    }

    public function isValidIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP) !== false;
    }

    public function isValidCidr(string $cidr): bool
    {
        try {
            Address::normalize($cidr);
            return str_contains($cidr, '/');
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    private function update(?string $address, bool $add): bool
    {
        // Keep a stable lock inode across atomic replacements.
        $lock = @fopen($this->path . '.lock', 'c');
        if (!$lock) {
            throw new RuntimeException("Cannot open lock for $this->path");
        }

        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException("Cannot lock $this->path");
            }
            clearstatcache();
            if (is_link($this->path) || (file_exists($this->path) && !is_file($this->path))) {
                throw new RuntimeException("Expected a regular file at $this->path");
            }

            $exists = file_exists($this->path);
            $lines = $this->getDenyList();
            $original = implode('', $lines);
            $entries = [];
            $pattern = $this->drop ? '/^(\S+)\s+1;$/' : '/^deny\s+(\S+);$/';
            foreach ($lines as $line) {
                if (trim($line) === '') {
                    continue;
                }
                if (!preg_match($pattern, trim($line), $matches)) {
                    throw new RuntimeException("Unexpected directive in $this->path");
                }
                $entries[Address::normalize($matches[1])] = true;
            }

            if ($address === null) {
                $entries = [];
            } elseif ($add) {
                $entries[$address] = true;
            } else {
                unset($entries[$address]);
            }

            $content = '';
            foreach ($entries as $ip => $_) {
                $content .= $this->drop ? "$ip 1;\n" : "deny $ip;\n";
            }
            if ($exists && $original === $content) {
                return true;
            }

            $this->replace($content);
            try {
                if ($this->reload !== null) {
                    ($this->reload)();
                }
            } catch (Throwable $error) {
                if ($exists) {
                    $this->replace($original);
                } elseif (!unlink($this->path)) {
                    throw new RuntimeException('Failed to roll back deny list', previous: $error);
                }
                throw $error;
            }

            return true;
        } finally {
            fclose($lock);
        }
    }

    private function replace(string $content): void
    {
        $temporary = $this->path . '.' . bin2hex(random_bytes(12)) . '.tmp';
        $file = @fopen($temporary, 'xb');
        if (!$file) {
            throw new RuntimeException("Cannot create temporary file for $this->path");
        }

        try {
            $mode = file_exists($this->path) ? fileperms($this->path) & 0777 : 0640;
            if (!chmod($temporary, $mode) || fwrite($file, $content) !== strlen($content)
                || !fflush($file) || !rename($temporary, $this->path)) {
                throw new RuntimeException("Cannot replace $this->path");
            }
        } finally {
            fclose($file);
            if (file_exists($temporary)) {
                unlink($temporary);
            }
        }
    }
}
