<?php

namespace GabeHirakawa\Fastdl\Sync;

/**
 * The folders and files a server owner ticked, stored as include and exclude rules.
 *
 * A path is selected when its nearest rule (the rule on the path itself or on its closest
 * ancestor) is an include. This lets a ticked folder contain an unticked subfolder, which in
 * turn can contain a ticked file, without ever listing every file.
 */
final class Selection
{
    public const UNCHECKED = 0;

    public const CHECKED = 1;

    public const PARTIAL = 2;

    /** @var array<string, bool> path => included */
    private array $rules = [];

    /**
     * @param  string[]  $includes
     * @param  string[]  $excludes
     */
    public function __construct(array $includes = [], array $excludes = [])
    {
        foreach ($excludes as $path) {
            $path = PathMapper::normalize((string) $path);
            if ($path !== null && $path !== '') {
                $this->rules[$path] = false;
            }
        }

        foreach ($includes as $path) {
            $path = PathMapper::normalize((string) $path);
            if ($path !== null && $path !== '') {
                $this->rules[$path] = true;
            }
        }

        $this->prune();
    }

    /** @return string[] */
    public function includes(): array
    {
        return array_keys(array_filter($this->rules));
    }

    /** @return string[] */
    public function excludes(): array
    {
        return array_keys(array_filter($this->rules, fn (bool $included) => !$included));
    }

    public function isEmpty(): bool
    {
        return $this->includes() === [];
    }

    public function isSelected(string $path): bool
    {
        $path = PathMapper::normalize($path);

        return $path !== null && $this->inherited($path, true);
    }

    /**
     * Tick state of a folder or file for the picker.
     */
    public function state(string $path): int
    {
        $path = PathMapper::normalize($path) ?? '';
        $base = $path === '' ? false : $this->inherited($path, true);

        $prefix = $path === '' ? '' : $path . '/';
        foreach ($this->rules as $rule => $included) {
            if ($included !== $base && ($prefix === '' || str_starts_with($rule, $prefix))) {
                return self::PARTIAL;
            }
        }

        return $base ? self::CHECKED : self::UNCHECKED;
    }

    /**
     * Tick or untick a path. Every rule below it is dropped, so the whole subtree follows.
     */
    public function set(string $path, bool $selected): void
    {
        $path = PathMapper::normalize($path);
        if ($path === null || $path === '') {
            return;
        }

        $prefix = $path . '/';
        foreach (array_keys($this->rules) as $rule) {
            if ($rule === $path || str_starts_with($rule, $prefix)) {
                unset($this->rules[$rule]);
            }
        }

        if ($this->inherited($path, false) !== $selected) {
            $this->rules[$path] = $selected;
        }

        $this->prune();
    }

    /**
     * The smallest set of paths that must be walked to find every selected file.
     *
     * @return string[]
     */
    public function roots(): array
    {
        $includes = $this->includes();
        sort($includes);

        $roots = [];
        foreach ($includes as $include) {
            foreach ($roots as $root) {
                if (str_starts_with($include, $root . '/')) {
                    continue 2;
                }
            }

            $roots[] = $include;
        }

        return $roots;
    }

    private function inherited(string $path, bool $includeSelf): bool
    {
        $current = $path;
        if (!$includeSelf) {
            $position = strrpos($current, '/');
            if ($position === false) {
                return false;
            }
            $current = substr($current, 0, $position);
        }

        while (true) {
            if (array_key_exists($current, $this->rules)) {
                return $this->rules[$current];
            }

            $position = strrpos($current, '/');
            if ($position === false) {
                return false;
            }

            $current = substr($current, 0, $position);
        }
    }

    /**
     * Drop rules that repeat what their ancestors already say.
     */
    private function prune(): void
    {
        ksort($this->rules);

        foreach (array_keys($this->rules) as $rule) {
            if ($this->rules[$rule] === $this->inherited($rule, false)) {
                unset($this->rules[$rule]);
            }
        }
    }
}
