<?php

namespace Bitrix\HumanResources\Item\Collection;

use ArrayIterator;
use Bitrix\HumanResources\Contract\Item;
use Bitrix\HumanResources\Contract\ItemCollection;
use Bitrix\HumanResources\Exception\WrongStructureItemException;

/**
 * @psalm-consistent-constructor
 * @psalm-consistent-templates
 * @implements ItemCollection<int|string, V>
 * @template V of Item
 */
abstract class BaseCollection implements ItemCollection
{
	/**
	 * Item class of the collection. Takes precedence over the "@extends BaseCollection<...>" docblock,
	 * which is unavailable when doc comments are stripped (opcache.save_comments=0).
	 *
	 * @var class-string<Item>|null
	 */
	protected const ITEM_CLASS = null;

	/** @var array<int|string, V> */
	protected array $itemMap = [];
	/** @var array<class-string<self>, class-string<Item>|null> */
	private static array $reflectionMap = [];
	protected int $totalCount = 0;

	/**
	 * @param \Bitrix\HumanResources\Contract\Item ...$items
	 *
	 * @throws \Bitrix\HumanResources\Exception\WrongStructureItemException
	 */
	public function __construct(Item ...$items)
	{
		if (!$items)
		{
			return;
		}

		foreach ($items as $item)
		{
			$this->add($item);
		}
	}

	/**
	 * @param \Bitrix\HumanResources\Contract\Item $item
	 *
	 * @return $this
	 */
	public function remove(Item $item): static
	{
		unset($this->itemMap[$item->id]);

		return $this;
	}

	final public function slice(int $offset, int $length): static
	{
		return new static(...array_slice($this->itemMap, $offset, $length));
	}

	/**
	 * @param V $item
	 *
	 * @return static
	 * @throws \Bitrix\HumanResources\Exception\WrongStructureItemException
	 */
	public function add(Item $item): static
	{
		if (!$this->validate($item))
		{
			throw new WrongStructureItemException('Item instance of: ' . get_class($item));
		}

		$this->itemMap[$item->id ?? sha1(random_bytes(10))] = $item;

		return $this;
	}

	public static function emptyList(): static
	{
		return new static();
	}

	protected function validate(Item $item): bool
	{
		$itemClass = $this->getItemClass();

		if ($itemClass === null || !($item instanceof $itemClass))
		{
			return false;
		}

		return true;
	}

	/**
	 * @template T
	 * @param callable(mixed...): T $closure
	 *
	 * @return array<int|string, T>
	 */
	public function map(callable $closure): array
	{
		return array_map($closure, $this->itemMap);
	}

	/**
	 * @param int $id
	 *
	 * @return V
	 */
	public function getItemById(int $id): mixed
	{
		if (isset($this->itemMap[$id]))
		{
			return $this->itemMap[$id];
		}

		return null;
	}

	/**
	 * @return array<V>
	 */
	public function getItemMap(): array
	{
		return $this->itemMap;
	}

	/**
	 * @return array<V>
	 */
	public function getValues(): array
	{
		return array_values($this->itemMap);
	}

	/**
	 * @return array<int|string>
	 */
	public function getKeys(): array
	{
		return array_keys($this->itemMap);
	}

	/**
	 * @return ArrayIterator<int|string, V>
	 */
	public function getIterator(): ArrayIterator
	{
		return new ArrayIterator($this->itemMap);
	}

	public function empty(): bool
	{
		return empty($this->itemMap);
	}

	public function count(): int
	{
		return $this->getIterator()->count();
	}

	public function totalCount(): int
	{
		return $this->totalCount === 0 ? $this->count() : $this->totalCount;
	}

	public function setTotalCount(int $count): static
	{
		$this->totalCount = $count;

		return $this;
	}

	/**
	 * @param Closure(V, int|string, static): bool $rule
	 *
	 * @return static
	 * @throws WrongStructureItemException
	 */
	public function filter(\Closure $rule): static
	{
		$collection = new static();

		foreach ($this->itemMap as $id => $item)
		{
			if ($rule($item, $id, $this))
			{
				$collection->add($item);
			}
		}

		return $collection;
	}

	/**
	 * @param Closure(V): bool $rule
	 *
	 * @return bool
	 */
	final public function exists(\Closure $rule): bool
	{
		foreach ($this->itemMap as $item)
		{
			if ($rule($item))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * @param Closure(V): bool $rule
	 *
	 * @return V|null
	 */
	public function findFirstByRule(\Closure $rule): ?Item
	{
		foreach ($this->itemMap as $item)
		{
			if ($rule($item))
			{
				return $item;
			}
		}

		return null;
	}

	private function getItemClass(): ?string
	{
		if (array_key_exists(static::class, self::$reflectionMap))
		{
			return self::$reflectionMap[static::class];
		}

		self::$reflectionMap[static::class] = $this->resolveItemClass();

		return self::$reflectionMap[static::class];
	}

	/**
	 * @return class-string<Item>|null
	 */
	private function resolveItemClass(): ?string
	{
		if (is_string(static::ITEM_CLASS) && $this->isItemClass(static::ITEM_CLASS))
		{
			return static::ITEM_CLASS;
		}

		$reflectionClass = new \ReflectionClass(static::class);
		while ($reflectionClass && $reflectionClass->getName() !== self::class)
		{
			$itemClass =
				$this->getItemClassFromDocComment($reflectionClass)
				?? $this->getItemClassByNamingConvention($reflectionClass)
			;
			if ($itemClass !== null)
			{
				return $itemClass;
			}

			$reflectionClass = $reflectionClass->getParentClass();
		}

		return null;
	}

	private function getItemClassFromDocComment(\ReflectionClass $reflectionClass): ?string
	{
		$docComment = $this->getDocComment($reflectionClass);
		if (
			!is_string($docComment)
			|| !preg_match('/@extends\s+BaseCollection<\s*([\w\\\\]+)\s*>/', $docComment, $matches)
		)
		{
			return null;
		}

		$itemClass = '\\Bitrix\\HumanResources\\' . ltrim($matches[1], '\\');

		return $this->isItemClass($itemClass) ? $itemClass : null;
	}

	/**
	 * Item\Collection\[Sub\]FooCollection -> Item\[Sub\]Foo
	 */
	private function getItemClassByNamingConvention(\ReflectionClass $reflectionClass): ?string
	{
		if ($reflectionClass->isAnonymous())
		{
			return null;
		}

		$itemClass = preg_replace(
			'/^(.+\\\\Item)\\\\Collection\\\\(.+)Collection$/',
			'$1\\\\$2',
			$reflectionClass->getName(),
			-1,
			$count,
		);
		if ($count !== 1 || !is_string($itemClass))
		{
			return null;
		}

		return $this->isItemClass($itemClass) ? $itemClass : null;
	}

	/**
	 * Separate method so tests can emulate stripped doc comments.
	 */
	protected function getDocComment(\ReflectionClass $reflectionClass): string|false
	{
		return $reflectionClass->getDocComment();
	}

	private function isItemClass(string $className): bool
	{
		return class_exists($className) && is_subclass_of($className, Item::class);
	}

	/**
	 * @return ?V
	 */
	public function getFirst(): ?Item
	{
		return array_values($this->itemMap)[0] ?? null;
	}

	/**
	 * @return ?V
	 */
	public function getLast(): ?Item
	{
		$count = $this->count();
		if ($count < 1)
		{
			return null;
		}

		return array_values($this->itemMap)[$count - 1] ?? null;
	}

	/**
	 * @param string $name
	 * @param array $arguments
	 *
	 * @return Item|null
	 */
	public function __call(string $name, array $arguments)
	{
		if (str_starts_with($name, 'getFirstBy'))
		{
			$property = lcfirst(substr($name, 10));
			$itemClass = $this->getItemClass();

			if ($itemClass !== null && property_exists($itemClass, $property))
			{
				return $this->getFirstByProperty($property, $arguments[0]);
			}
		}

		throw new \BadMethodCallException("Unknown method '{$name}'");
	}

	/**
	 * @param string $property
	 * @param $value
	 *
	 * @return Item|null
	 */
	private function getFirstByProperty(string $property, $value): ?Item
	{
		if (!$value)
		{
			return null;
		}

		foreach ($this as $item)
		{
			if ($item->$property === $value)
			{
				return $item;
			}
		}

		return null;
	}
}
