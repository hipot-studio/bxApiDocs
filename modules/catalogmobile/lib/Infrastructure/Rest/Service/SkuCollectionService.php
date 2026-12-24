<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Service;

use Bitrix\Catalog\v2\Image\DetailImage;
use Bitrix\Catalog\v2\Image\MorePhotoImage;
use Bitrix\Catalog\v2\Image\PreviewImage;
use Bitrix\Catalog\v2\IoC\ServiceContainer;
use Bitrix\Catalog\v2\Product\BaseProduct;
use Bitrix\Catalog\v2\Sku\BaseSku;
use Bitrix\Iblock\PropertyTable;
use Bitrix\Mobile\UI\File;
use Bitrix\Rest\V3\Exception\EntityNotFoundException;

/**
 * Lists the trade offers of the product a variation belongs to.
 *
 * The old layer built the same list but paid for every image with a request of its own, so a product
 * with hundreds of offers cost hundreds of them. Here the images of the whole page are read at once,
 * and the page itself is asked of the database rather than cut out of everything the product holds.
 */
final class SkuCollectionService
{
	private const GALLERY_FIELD = 'gallery';

	public function __construct(private readonly AccessSupport $accessSupport)
	{
	}

	/**
	 * The offers come out ordered by id, and that order is what makes the cursor of the answer mean
	 * anything: the caller asks for one more page by the id it stopped at. The id is therefore the key of
	 * every row rather than a field of it: a caller that did not ask for the id still gets a page it can
	 * continue.
	 *
	 * A gallery nobody asked for is not read at all - the pictures of a page cost a query of their own,
	 * and a caller allowed the names of the offers alone must not pay for them.
	 *
	 * @param int $limit how many offers to build at most
	 * @param int $afterId id the previous page stopped at; the page starts past it, 0 starts from the first offer
	 * @param array $fields fields of the offer that were asked for; an empty list means all of them
	 * @return array<int, array{ID: int, NAME: ?string, GALLERY?: File[]}> keyed and ordered by the id of the offer
	 * @throws \Bitrix\Rest\V3\Exception\AccessDeniedException
	 * @throws EntityNotFoundException
	 */
	public function listByVariation(int $variationId, int $limit, int $afterId = 0, array $fields = []): array
	{
		$this->accessSupport->assertCatalogRead();

		$product = $this->loadParentProduct($variationId);
		$skus = $this->loadSkus($product, $limit, $afterId);

		$gallery = self::isRequested(self::GALLERY_FIELD, $fields)
			? self::loadGallery($product, $skus)
			: null
		;

		$rows = [];
		foreach ($skus as $skuId => $sku)
		{
			$row = [
				'ID' => $skuId,
				'NAME' => $sku->getName(),
			];
			if ($gallery !== null)
			{
				$row['GALLERY'] = $gallery[$skuId] ?? [];
			}

			$rows[$skuId] = $row;
		}

		return $rows;
	}

	/**
	 * The files of the whole page, kept apart by the offer they belong to and in the order the gallery
	 * lists them. A picture whose file is gone leaves the gallery instead of taking a place in it as an
	 * empty value.
	 *
	 * @param array<int, BaseSku> $skus
	 * @return array<int, File[]> keyed by the id of the offer
	 */
	private static function loadGallery(BaseProduct $product, array $skus): array
	{
		$galleryFileIds = self::collectGalleryFileIds($product, $skus);

		$files = File::loadBatch(array_merge([], ...array_values($galleryFileIds)));

		$gallery = [];
		foreach ($galleryFileIds as $skuId => $fileIds)
		{
			$gallery[$skuId] = array_values(array_filter(
				array_map(static fn(int $fileId): ?File => $files[$fileId] ?? null, $fileIds),
			));
		}

		return $gallery;
	}

	/**
	 * A field asked for by value alone is named by value; a field asked for a level deeper is named by key.
	 * An empty list means every field of this level.
	 */
	private static function isRequested(string $field, array $fields): bool
	{
		return $fields === []
			|| in_array($field, $fields, true)
			|| array_key_exists($field, $fields)
		;
	}

	/**
	 * The page is cut by the query rather than by the answer: a product may hold thousands of offers,
	 * and building all of them to give three hundred out is the cost the public contract promises not
	 * to charge. The offers of a product without an offer iblock are the product itself, so there is
	 * nothing to query and the collection of the product answers instead.
	 *
	 * @return array<int, BaseSku> keyed and ordered by the id of the offer
	 */
	private function loadSkus(BaseProduct $product, int $limit, int $afterId): array
	{
		if ($limit <= 0)
		{
			return [];
		}

		$repository = $product->isSimple()
			? null
			: ServiceContainer::getSkuRepository((int)$product->getIblockId())
		;
		if ($repository === null)
		{
			return self::sliceOwnCollection($product, $limit, $afterId);
		}

		$skus = [];
		$params = [
			'filter' => $afterId > 0 ? ['>ID' => $afterId] : [],
			'order' => ['ID' => 'ASC'],
			'nav' => ['nTopCount' => $limit],
		];
		foreach ($repository->getEntitiesByProduct($product, $params) as $sku)
		{
			$skus[(int)$sku->getId()] = $sku;
		}

		return $skus;
	}

	/**
	 * @return array<int, BaseSku> keyed and ordered by the id of the offer
	 */
	private static function sliceOwnCollection(BaseProduct $product, int $limit, int $afterId): array
	{
		$skus = [];
		foreach ($product->getSkuCollection() as $sku)
		{
			$skuId = (int)$sku->getId();
			if ($afterId > 0 && $skuId <= $afterId)
			{
				continue;
			}

			$skus[$skuId] = $sku;
		}

		ksort($skus);

		return array_slice($skus, 0, $limit, true);
	}

	/**
	 * A variation of a product that is gone answers the same way as a variation that never existed:
	 * the old layer replied with an empty list here, and the caller could not tell one from the other.
	 *
	 * @throws EntityNotFoundException
	 */
	private function loadParentProduct(int $variationId): BaseProduct
	{
		$sku = $variationId > 0
			? ServiceContainer::getRepositoryFacade()->loadVariation($variationId)
			: null
		;

		$product = $sku?->getParent();
		if (
			!$product instanceof BaseProduct
			|| !$this->accessSupport->canReadElement((int)$product->getIblockId(), (int)$product->getId())
		)
		{
			// The right to read the catalog is held by the whole of it and says nothing about a single
			// information block, so a product of a block closed to the caller is answered exactly as a
			// product that is not there - offers, names and pictures alike stay behind that one answer.
			throw new EntityNotFoundException($variationId);
		}

		return $product;
	}

	/**
	 * The images of the whole page cost the same however large the page is. Asking an offer for its own
	 * images is what grows: the catalog answers by reading the properties and then the files of that one
	 * offer, three queries an offer, so a page of three hundred pays nine hundred of them. Here the
	 * pictures of an offer are fields the page query has already brought, and the gallery property of
	 * every offer on the page is asked once for all of them.
	 *
	 * @param array<int, BaseSku> $skus
	 * @return array<int, int[]> file ids of every offer, keyed and ordered the way the offers are
	 */
	private static function collectGalleryFileIds(BaseProduct $product, array $skus): array
	{
		if ($skus === [])
		{
			return [];
		}

		$morePhotoIds = self::loadMorePhotoIds((int)reset($skus)->getIblockId(), array_keys($skus));

		$productFileIds = null;
		$galleryFileIds = [];
		foreach ($skus as $skuId => $sku)
		{
			$fileIds = self::pictureFieldIds($sku);
			foreach ($morePhotoIds[$skuId] ?? [] as $fileId)
			{
				$fileIds[] = $fileId;
			}

			// An offer carrying no image of its own shows the images of the product, the way the catalog
			// answers for the front image of an offer. The product is asked once for the whole page.
			if ($fileIds === [])
			{
				$productFileIds ??= self::productImageIds($product);
				$fileIds = $productFileIds;
			}

			$galleryFileIds[$skuId] = $fileIds;
		}

		return $galleryFileIds;
	}

	/**
	 * The two pictures an element carries as fields of its own, in the order the catalog puts them in.
	 *
	 * @return int[]
	 */
	private static function pictureFieldIds(BaseSku $sku): array
	{
		$fileIds = [];
		foreach ([PreviewImage::CODE, DetailImage::CODE] as $field)
		{
			$fileId = (int)$sku->getField($field);
			if ($fileId > 0)
			{
				$fileIds[] = $fileId;
			}
		}

		return $fileIds;
	}

	/**
	 * The gallery property of a whole page of offers, read in one query.
	 *
	 * @param int[] $skuIds
	 * @return array<int, int[]> file ids of the property, keyed by the id of the offer
	 */
	private static function loadMorePhotoIds(int $iblockId, array $skuIds): array
	{
		$propertyId = (int)(PropertyTable::getRow([
			'select' => ['ID'],
			'filter' => ['=IBLOCK_ID' => $iblockId, '=CODE' => MorePhotoImage::CODE],
		])['ID'] ?? 0);
		if ($propertyId <= 0)
		{
			return [];
		}

		$fileIds = [];
		$rows = \CIBlockElement::GetPropertyValues($iblockId, ['ID' => $skuIds], false, ['ID' => $propertyId]);
		while ($row = $rows->Fetch())
		{
			$skuId = (int)$row['IBLOCK_ELEMENT_ID'];
			foreach ((array)($row[$propertyId] ?? []) as $value)
			{
				$fileId = (int)$value;
				if ($fileId > 0)
				{
					$fileIds[$skuId][] = $fileId;
				}
			}
		}

		return $fileIds;
	}

	/**
	 * @return int[]
	 */
	private static function productImageIds(BaseProduct $product): array
	{
		$fileIds = [];
		foreach ($product->getImageCollection()->toArray() as $image)
		{
			$fileId = (int)($image['ID'] ?? 0);
			if ($fileId > 0)
			{
				$fileIds[] = $fileId;
			}
		}

		return $fileIds;
	}

}
