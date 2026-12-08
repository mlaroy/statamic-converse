<?php

namespace Cascadia\StatamicConverse\Support;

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
                return trim($m[1], " \t\"'");
            }
        }

        return null;
    }

    /**
     * @param  array<string, string|null>  $values  null removes the variable
     */
    public function set(array $values): void
    {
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

    protected function format(string $value): string
    {
        return preg_match('/[\s#"\'$]/', $value) ? '"'.addcslashes($value, '"\\$').'"' : $value;
    }
}
