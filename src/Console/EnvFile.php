<?php

namespace ZidDevKit\Laravel\Console;

/** Minimal .env editor: add missing keys, set or remove keys, keep everything else (comments, order) untouched. */
class EnvFile
{
    public function __construct(private string $path) {}

    public function exists(): bool
    {
        return is_file($this->path);
    }

    public function get(string $key): ?string
    {
        if (! $this->exists()) {
            return null;
        }
        if (preg_match('/^'.preg_quote($key, '/').'=(.*)$/m', (string) file_get_contents($this->path), $m)) {
            return trim(trim($m[1]), '"\'');
        }

        return null;
    }

    /** @param array<string,string> $values  Set every key (replacing existing lines). */
    public function set(array $values, ?string $header = null): void
    {
        $text = $this->exists() ? (string) file_get_contents($this->path) : '';
        $append = [];
        foreach ($values as $k => $v) {
            $line = $k.'='.$this->quote($v);
            $re = '/^'.preg_quote($k, '/').'=.*$/m';
            if (preg_match($re, $text)) {
                $text = preg_replace($re, str_replace('$', '\$', $line), $text);
            } else {
                $append[] = $line;
            }
        }
        if ($append) {
            $text = rtrim($text, "\n")."\n\n".($header ? "# {$header}\n" : '').implode("\n", $append)."\n";
        }
        file_put_contents($this->path, ltrim($text, "\n"));
    }

    /** @param array<string,string> $values  Add only the keys that are missing. Returns the keys added. */
    public function addMissing(array $values, ?string $header = null): array
    {
        $missing = array_filter($values, fn ($v, $k) => $this->get($k) === null, ARRAY_FILTER_USE_BOTH);
        if ($missing) {
            $this->set($missing, $header);
        }

        return array_keys($missing);
    }

    /** Append commented-out lines (e.g. "# KEY=") unless KEY already appears, set or commented. Returns whether it wrote. */
    public function addCommented(string $key, string $comment): bool
    {
        $text = $this->exists() ? (string) file_get_contents($this->path) : '';
        if (preg_match('/^\s*#?\s*'.preg_quote($key, '/').'=/m', $text)) {
            return false;
        }
        file_put_contents($this->path, rtrim($text, "\n")."\n# {$comment}\n# {$key}=\n");

        return true;
    }

    /** @param string[] $keys */
    public function remove(array $keys): void
    {
        if (! $this->exists()) {
            return;
        }
        $text = (string) file_get_contents($this->path);
        foreach ($keys as $k) {
            $text = preg_replace('/^'.preg_quote($k, '/').'=.*\n?/m', '', $text);
        }
        file_put_contents($this->path, $text);
    }

    private function quote(string $v): string
    {
        return preg_match('/[\s#"\']/', $v) ? '"'.addcslashes($v, '"\\').'"' : $v;
    }
}
