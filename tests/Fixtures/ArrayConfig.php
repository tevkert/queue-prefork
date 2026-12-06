<?php

namespace Tevkert\QueuePrefork\Tests\Fixtures;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Arr;

/** The app's config for unit tests: illuminate/config isn't a dependency of the package. */
class ArrayConfig implements Repository
{
    public function __construct(private array $items = []) {}

    public function has($key)
    {
        return Arr::has($this->items, $key);
    }

    public function get($key, $default = null)
    {
        return Arr::get($this->items, $key, $default);
    }

    public function all()
    {
        return $this->items;
    }

    public function set($key, $value = null)
    {
        foreach (is_array($key) ? $key : [$key => $value] as $name => $item) {
            Arr::set($this->items, $name, $item);
        }
    }

    public function prepend($key, $value)
    {
        $this->set($key, [$value, ...(array) $this->get($key, [])]);
    }

    public function push($key, $value)
    {
        $this->set($key, [...(array) $this->get($key, []), $value]);
    }
}
