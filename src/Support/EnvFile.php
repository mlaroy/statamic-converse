<?php

namespace Cascadia\StatamicConverse\Support;

use InvalidArgumentException;

/**
 * Sets or removes variables in the app's .env file, keeping every other line.
 */
class EnvFile
{
    public function __construct(protected ?string $path = null)
    {
        $this->path ??= app()->environmentFilePath();
    }

    public function get(string $key): ?string
    {
        foreach ($this->lines() as $line) {
            if (preg_match('/^'.preg_quote($key, '/').'=(.*)$/', $line, $m)) {
                return $this->parse(trim($m[1]));
            }
        }

        return null;
    }

    /**
     * @param  array<string, string|null>  $values  null removes the variable
     *
     * @throws InvalidArgumentException when a value has a line break
     */
    public function set(array $values): void
    {
        foreach ($values as $key => $value) {
            if ($value !== null && preg_match('/[\r\n]/', $value)) {
                throw new InvalidArgumentException("The value for {$key} can't contain a line break.");
            }
        }

        $lines = $this->lines();

        foreach ($values as $key => $value) {
            $found = false;

            foreach ($lines as $i => $line) {
                if (str_starts_with($line, $key.'=')) {
                    $found = true;
                    if ($value === null) {
                        unset($lines[$i]);
                    } else {
                        $lines[$i] = $key.'='.$this->format($value);
                    }
                }
            }

            if (! $found && $value !== null) {
                $lines[] = $key.'='.$this->format($value);
            }
        }

        file_put_contents($this->path, rtrim(implode("\n", $lines))."\n");
    }

    /** @return array<int, string> */
    protected function lines(): array
    {
        return file_exists($this->path) ? explode("\n", rtrim((string) file_get_contents($this->path), "\n")) : [];
    }

    /**
     * A value as written: "double quoted" (with \", \\ and \$ escapes),
     * 'single quoted', or bare.
     */
    protected function parse(string $value): string
    {
        if (strlen($value) >= 2 && $value[0] === '"' && str_ends_with($value, '"')) {
            return preg_replace('/\\\\(["\\\\$])/', '$1', substr($value, 1, -1));
        }

        if (strlen($value) >= 2 && $value[0] === "'" && str_ends_with($value, "'")) {
            return substr($value, 1, -1);
        }

        return $value;
    }

    protected function format(string $value): string
    {
        return preg_match('/[\s#"\'$]/', $value) ? '"'.addcslashes($value, '"\\$').'"' : $value;
    }
}
