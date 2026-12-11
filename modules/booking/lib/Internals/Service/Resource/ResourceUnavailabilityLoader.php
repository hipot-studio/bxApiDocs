<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Service\Resource;

use Bitrix\Booking\Entity\Resource\Resource;
use Bitrix\Booking\Entity\Resource\ResourceCollection;
use Bitrix\Booking\Internals\Container;
use Bitrix\Booking\Internals\Repository\ResourceRepositoryInterface;
use Bitrix\Booking\Provider\Params\Resource\ResourceFilter;
use Bitrix\Booking\Provider\Params\Resource\ResourceSelect;

/**
 * Resources read without the DATA block the period lives in look open to every availability check.
 */
class ResourceUnavailabilityLoader
{
	private ResourceRepositoryInterface|null $resourceRepository;

	public function __construct(ResourceRepositoryInterface|null $resourceRepository = null)
	{
		$this->resourceRepository = $resourceRepository;
	}

	public function load(ResourceCollection $resourceCollection): void
	{
		$this->fill($this->collectAddressable($resourceCollection, skipLoaded: true));
	}

	/**
	 * Reads under a lock inside the writing transaction: a close either got in before or waits for it.
	 */
	public function reloadUnderLock(ResourceCollection $resourceCollection): void
	{
		$resources = $this->collectAddressable($resourceCollection, skipLoaded: false);
		if (empty($resources))
		{
			return;
		}

		$this->getRepository()->lockUnavailability(array_keys($resources));

		$this->fill($resources);
	}

	/**
	 * @param array<int, Resource> $resources
	 */
	private function fill(array $resources): void
	{
		if (empty($resources))
		{
			return;
		}

		$loaded = $this->getRepository()->getList(
			filter: new ResourceFilter([
				'ID' => array_keys($resources),
				'INCLUDE_DELETED' => true,
			]),
			select: (new ResourceSelect(['DATA']))->prepareSelect(),
		);

		/** @var Resource $resource */
		foreach ($loaded as $resource)
		{
			$resources[$resource->getId()]
				?->setUnavailableFrom($resource->getUnavailableFrom())
				->setUnavailableUntil($resource->getUnavailableUntil())
			;
		}
	}

	/**
	 * @return array<int, Resource>
	 */
	private function collectAddressable(ResourceCollection $resourceCollection, bool $skipLoaded): array
	{
		$addressable = [];

		/** @var Resource $resource */
		foreach ($resourceCollection as $resource)
		{
			// an external resource keeps no DATA block of its own and can carry no period
			if ($resource->isExternal() || ($skipLoaded && $resource->isUnavailabilityLoaded()))
			{
				continue;
			}

			$id = $resource->getId();
			if ($id)
			{
				$addressable[$id] = $resource;
			}
		}

		return $addressable;
	}

	private function getRepository(): ResourceRepositoryInterface
	{
		return $this->resourceRepository ??= Container::getResourceRepository();
	}
}
