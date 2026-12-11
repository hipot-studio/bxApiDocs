<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField;

use Bitrix\Crm\Entity\EntityEditorOptionParser;
use Bitrix\Crm\V2\Internal\Entity\SystemField\NameDictionary;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Security\Cipher;
use Bitrix\Main\Security\SecurityException;
use Bitrix\Main\Security\Sign\Signer;
use Bitrix\Main\Web\Json;

/**
 * The layout of a card without the elements of the fields closed to its reader - the one place every surface
 * that hands a layout to an employee comes to.
 *
 * Two shapes of the answer, because a layout is handed over for two purposes.
 *
 * The editor draws a layout and saves a section the way it has drawn it: an element without a field on the
 * page does not come back. So for the editor an element closed to the reader is not dropped but carried,
 * sealed, in the data of its own section - the editor keeps the data of a section as it is - and is put back
 * on its place (after the element that preceded it) whenever the layout is read ({@see self::forEditor()},
 * {@see self::restore()}).
 *
 * Every other surface an employee reads a layout through - REST, the tools of the assistant - gets the layout
 * without the closed elements and without anything carried ({@see self::withoutNames()}); what such a
 * surface writes back is completed on the server from the layout that was stored ({@see self::keepNames()}).
 *
 * What is carried is sealed for one layout: the signature covers the entity type, the identifier of the
 * layout and the name of the section, and is checked before anything is decrypted. A block moved into
 * another layout, or made by anybody but this portal, is never opened.
 *
 * Nothing else is touched: a layout of an administrator is left as it is.
 *
 * @internal
 */
final class EditorLayoutConcealment
{
	/** The key of the data of a section that carries its closed elements. */
	public const DATA_KEY = 'concealedElements';

	/** The layout a card assembles for its editor: it has no identifier until the editor names one. */
	public const LAYOUT_OF_CARD = '';

	/** The entity types whose layout naming no pipeline is the one of the default pipeline, 0. */
	private const TYPES_WITH_DEFAULT_PIPELINE_ZERO = [
		\CCrmOwnerType::Deal,
		\CCrmOwnerType::Contact,
		\CCrmOwnerType::Company,
	];

	/** The longest identifier of a layout the storage keeps: a longer one names no layout. */
	private const MAX_LAYOUT_ID_LENGTH = 255;

	private const SECRET_SALT = 'crm.entity.editor.concealed.elements';
	private const SIGNATURE_SALT = 'crm.entity.editor.concealed.elements.sign';
	private const SIGNATURE_SEPARATOR = '.';
	private const TYPE_SECTION = 'section';

	/** The longest block read or written, in characters, and the most elements one block carries. */
	private const MAX_SEALED_LENGTH = 262144;
	private const MAX_ENTRIES = 500;

	/** The shortest body the cipher reads: its vector, the hash it checks and the shortest list. */
	private const MIN_ENCRYPTED_LENGTH = 50;

	private ?string $secret = null;
	private ?Cipher $cipher = null;
	private ?Signer $signer = null;

	public function __construct(private ?LegacySurfaceGuard $guard = null)
	{
	}

	/**
	 * The layout with every element carried for it put back into its section. The same for every reader.
	 *
	 * A block that is not opened - sealed for another layout, by another key or in another form - stays in
	 * the data of its section as it is: nothing is put back out of it, and nothing of it is lost should the
	 * layout be saved again.
	 *
	 * @param array<int|string, mixed> $config
	 * @return array<int|string, mixed>
	 */
	public function restore(array $config, int $entityTypeId, string $layoutId): array
	{
		$present = self::presentNames($config);

		return self::mapSections($config, function (array $section) use (&$present, $entityTypeId, $layoutId): array {
			$data = is_array($section['data'] ?? null) ? $section['data'] : [];
			if (!array_key_exists(self::DATA_KEY, $data))
			{
				return $section;
			}

			$entries = $this->unseal($data[self::DATA_KEY], self::bindingOf($entityTypeId, $layoutId, $section));
			if ($entries === null)
			{
				return $section;
			}

			$section = self::withoutBlock($section);
			$section['elements'] = self::withEntries(self::elementsOf($section), $entries, $present);

			return $section;
		});
	}

	/**
	 * The layout an editor draws: without the elements closed to the reader, each carried in the data of its
	 * section.
	 *
	 * An element is closed when the editor has no field of that name - the card has already cut it out of its
	 * composition - and the settings of the system fields close that name to the reader in some pipeline. The
	 * identifier of the layout is given by the client, so the layout answers for itself as well: a layout of
	 * another pipeline of the same entity type loses every name closed to the reader in that pipeline, whatever
	 * the fields of the editor are, and a layout of another entity type - every name closed in that type.
	 *
	 * @param array<int|string, mixed> $config
	 * @param list<string> $fieldNames the names of the fields the editor is given
	 * @return array<int|string, mixed>
	 */
	public function forEditor(
		array $config,
		int $entityTypeId,
		string $layoutId,
		int $readerId,
		array $fieldNames,
	): array
	{
		$closed = [];
		if (EntityType::isValid($entityTypeId))
		{
			$shown = array_fill_keys($fieldNames, true);
			foreach ($this->closedNames(EntityType::fromId($entityTypeId), null, $readerId) as $name)
			{
				if (!isset($shown[$name]))
				{
					$closed[$name] = $name;
				}
			}
		}

		[$ownerTypeId, $ownerCategoryId] = self::ownerOf($layoutId);
		if ($ownerTypeId !== null)
		{
			$categoryIds = $ownerTypeId === $entityTypeId
				? self::pipelineOf($ownerTypeId, $ownerCategoryId)
				: null
			;
			if ($ownerTypeId !== $entityTypeId || $categoryIds !== null)
			{
				foreach ($this->closedNames(EntityType::fromId($ownerTypeId), $categoryIds, $readerId) as $name)
				{
					$closed[$name] = $name;
				}
			}
		}

		return $this->concealNames($config, array_values($closed), $entityTypeId, $layoutId);
	}

	/**
	 * The pipeline a layout of the entity type belongs to, as the scope of the settings of the system fields.
	 *
	 * @return int[]|null null - the identifier names no pipeline and the type has no default one
	 */
	public static function pipelineOf(int $entityTypeId, ?int $categoryId): ?array
	{
		if ($categoryId === null && in_array($entityTypeId, self::TYPES_WITH_DEFAULT_PIPELINE_ZERO, true))
		{
			// The layout of such a card naming no pipeline is the one of the default pipeline.
			$categoryId = 0;
		}

		return $categoryId === null ? null : [$categoryId];
	}

	/**
	 * The layout without the elements of the given names, each carried in the data of its section.
	 *
	 * @param array<int|string, mixed> $config
	 * @param list<string> $names
	 * @return array<int|string, mixed>
	 */
	public function concealNames(array $config, array $names, int $entityTypeId, string $layoutId): array
	{
		if ($names === [])
		{
			return $config;
		}

		$closed = array_fill_keys($names, true);

		return self::mapSections($config, function (array $section) use ($closed, $entityTypeId, $layoutId): array {
			[$kept, $entries] = self::split($section, $closed);
			if ($entries === [])
			{
				return $section;
			}

			// A closed element leaves the layout even when it cannot be sealed: its place is lost, its name
			// is not shown.
			$section['elements'] = $kept;
			$sealed = $this->seal($entries, self::bindingOf($entityTypeId, $layoutId, $section));
			if ($sealed !== null)
			{
				$data = is_array($section['data'] ?? null) ? $section['data'] : [];
				$section['data'] = [self::DATA_KEY => $sealed] + $data;
			}

			return $section;
		});
	}

	/**
	 * The layout a reader is handed outside the editor: without the elements of the given names and without
	 * anything carried.
	 *
	 * @param array<int|string, mixed> $config
	 * @param list<string> $names
	 * @return array<int|string, mixed>
	 */
	public function withoutNames(array $config, array $names): array
	{
		$closed = array_fill_keys($names, true);

		return self::mapSections($config, static function (array $section) use ($closed): array {
			if ($closed !== [])
			{
				[$section['elements']] = self::split($section, $closed);
			}

			return self::withoutBlock($section);
		});
	}

	/**
	 * The section without what it carries. The data the block was the whole of goes with it: an empty data left
	 * behind would tell the reader that the section has something closed.
	 *
	 * @param array<string, mixed> $section
	 * @return array<string, mixed>
	 */
	private static function withoutBlock(array $section): array
	{
		if (!is_array($section['data'] ?? null) || !array_key_exists(self::DATA_KEY, $section['data']))
		{
			return $section;
		}

		unset($section['data'][self::DATA_KEY]);
		if ($section['data'] === [])
		{
			unset($section['data']);
		}

		return $section;
	}

	/**
	 * The layout a reader writes, completed with the elements of the given names the stored layout has and
	 * the written one has not: each goes into its own section, to the place it stood on. The section is
	 * found by its name, and by its title when the writer names its sections anew. A section the writer
	 * dropped takes its elements with it, the closed ones as well as the others.
	 *
	 * @param array<int|string, mixed> $written
	 * @param array<int|string, mixed> $stored
	 * @param list<string> $names
	 * @return array<int|string, mixed>
	 */
	public function keepNames(array $written, array $stored, array $names): array
	{
		if ($names === [])
		{
			return $written;
		}

		$closed = array_fill_keys($names, true);
		$byName = [];
		$byTitle = [];
		self::mapSections($stored, static function (array $section) use (&$byName, &$byTitle, $closed): array {
			[, $entries] = self::split($section, $closed);
			if ($entries !== [])
			{
				$byName[(string)($section['name'] ?? '')] ??= $entries;
				$title = (string)($section['title'] ?? '');
				if ($title !== '')
				{
					$byTitle[$title] ??= $entries;
				}
			}

			return $section;
		});
		if ($byName === [])
		{
			return $written;
		}

		$present = self::presentNames($written);

		return self::mapSections($written, static function (array $section) use ($byName, $byTitle, &$present): array {
			$entries = $byName[(string)($section['name'] ?? '')] ?? $byTitle[(string)($section['title'] ?? '')] ?? [];
			if ($entries !== [])
			{
				$section['elements'] = self::withEntries(self::elementsOf($section), $entries, $present);
			}

			return $section;
		});
	}

	/**
	 * The names of the elements closed to the reader, in both dictionaries a layout is written in.
	 *
	 * @param int[]|null $categoryIds null - the pipeline is not known, the names closed in any of them
	 * @return list<string>
	 */
	public function closedNames(EntityType $entityType, ?array $categoryIds, int $readerId): array
	{
		$guard = $this->guard ??= new LegacySurfaceGuard();

		$closed = [];
		foreach ([NameDictionary::Legacy, NameDictionary::Canonical] as $dictionary)
		{
			foreach ($guard->unavailableNames($entityType, $categoryIds, $readerId, $dictionary) as $name)
			{
				$closed[$name] = $name;
			}
		}

		return array_values($closed);
	}

	/**
	 * The entity type and the pipeline the identifier of a layout names, when the type is one the settings of
	 * the system fields know. An identifier longer than a stored one may be is not read at all.
	 *
	 * @return array{0: ?int, 1: ?int}
	 */
	private static function ownerOf(string $layoutId): array
	{
		if ($layoutId === '' || strlen($layoutId) > self::MAX_LAYOUT_ID_LENGTH)
		{
			return [null, null];
		}

		try
		{
			$parsed = (new EntityEditorOptionParser())->parse($layoutId);
			$entityTypeId = $parsed->entityTypeId();
			$categoryId = $parsed->categoryId();
		}
		catch (\Throwable)
		{
			return [null, null];
		}

		if ($entityTypeId === null || !EntityType::isValid($entityTypeId))
		{
			return [null, null];
		}

		return [$entityTypeId, $categoryId === null ? null : (int)$categoryId];
	}

	/**
	 * The elements of a section apart: the ones that stay, and the closed ones with the place of each.
	 *
	 * @param array<string, mixed> $section
	 * @param array<string, true> $closed
	 * @return array{list<mixed>, list<array{element: mixed, after: ?string, index: int}>}
	 */
	private static function split(array $section, array $closed): array
	{
		$kept = [];
		$entries = [];
		$previous = null;
		foreach (self::elementsOf($section) as $index => $element)
		{
			$name = self::nameOf($element);
			if (isset($closed[$name]))
			{
				$entries[] = ['element' => $element, 'after' => $previous, 'index' => $index];
			}
			else
			{
				$kept[] = $element;
			}

			if ($name !== '')
			{
				$previous = $name;
			}
		}

		return [$kept, $entries];
	}

	/**
	 * @param list<mixed> $elements
	 * @param list<mixed> $entries
	 * @param array<string, true> $present the names the layout already carries, completed with the added ones
	 * @return list<mixed>
	 */
	private static function withEntries(array $elements, array $entries, array &$present): array
	{
		foreach ($entries as $entry)
		{
			$element = is_array($entry) && is_array($entry['element'] ?? null) ? $entry['element'] : null;
			$name = $element === null ? '' : self::nameOf($element);
			if ($name === '' || isset($present[$name]))
			{
				continue;
			}

			array_splice($elements, self::placeOf($elements, $entry), 0, [$element]);
			$present[$name] = true;
		}

		return $elements;
	}

	/**
	 * @param array<int|string, mixed> $config
	 * @return array<string, true>
	 */
	private static function presentNames(array $config): array
	{
		$present = [];
		self::mapSections($config, static function (array $section) use (&$present): array {
			foreach (self::elementsOf($section) as $element)
			{
				$present[self::nameOf($element)] = true;
			}

			return $section;
		});

		return $present;
	}

	/**
	 * What a block is sealed for: the entity type, the layout and the section it stands in.
	 *
	 * @param array<string, mixed> $section
	 */
	private static function bindingOf(int $entityTypeId, string $layoutId, array $section): string
	{
		return implode("\n", [$entityTypeId, mb_strtolower($layoutId), (string)($section['name'] ?? '')]);
	}

	/**
	 * @param list<array{element: mixed, after: ?string, index: int}> $entries
	 * @return string|null null - the elements cannot be carried: too many of them, or the cipher refused
	 */
	private function seal(array $entries, string $binding): ?string
	{
		if (count($entries) > self::MAX_ENTRIES)
		{
			return null;
		}

		try
		{
			$encoded = base64_encode($this->cipher()->encrypt(Json::encode($entries), $this->secret()));
			$sealed = $encoded . self::SIGNATURE_SEPARATOR . $this->signatureOf($encoded, $binding);
		}
		catch (SecurityException|ArgumentException)
		{
			return null;
		}

		return strlen($sealed) > self::MAX_SEALED_LENGTH ? null : $sealed;
	}

	/**
	 * What a block carries, or null when it is not a block sealed by this portal for this very place. The
	 * signature is checked before anything is decrypted.
	 *
	 * @return list<array{element: array<string, mixed>, after: ?string, index: int}>|null
	 */
	private function unseal(mixed $sealed, string $binding): ?array
	{
		if (!is_string($sealed) || strlen($sealed) > self::MAX_SEALED_LENGTH)
		{
			return null;
		}

		$parts = explode(self::SIGNATURE_SEPARATOR, $sealed);
		if (count($parts) !== 2)
		{
			return null;
		}

		[$encoded, $signature] = $parts;
		$encrypted = base64_decode($encoded, true);
		if (!is_string($encrypted) || strlen($encrypted) < self::MIN_ENCRYPTED_LENGTH)
		{
			return null;
		}

		try
		{
			if (!hash_equals($this->signatureOf($encoded, $binding), $signature))
			{
				return null;
			}

			$entries = Json::decode($this->cipher()->decrypt($encrypted, $this->secret()));
		}
		catch (SecurityException|ArgumentException)
		{
			return null;
		}

		return self::areEntries($entries) ? $entries : null;
	}

	/** A list of `{element: {name: a string, ...}, after: a name or null, index: a place}` and nothing else. */
	private static function areEntries(mixed $entries): bool
	{
		if (!is_array($entries) || !array_is_list($entries) || count($entries) > self::MAX_ENTRIES)
		{
			return false;
		}

		foreach ($entries as $entry)
		{
			$isEntry = is_array($entry)
				&& is_array($entry['element'] ?? null)
				&& is_string($entry['element']['name'] ?? null)
				&& $entry['element']['name'] !== ''
				&& (!isset($entry['after']) || is_string($entry['after']))
				&& is_int($entry['index'] ?? null)
				&& $entry['index'] >= 0
			;
			if (!$isEntry)
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * @throws ArgumentException
	 */
	private function signatureOf(string $encoded, string $binding): string
	{
		return $this->signer()->getSignature($binding . "\n" . $encoded, self::SIGNATURE_SALT);
	}

	/** A key of this portal alone: the signer derives it from its own secret. */
	private function secret(): string
	{
		return $this->secret ??= $this->signer()->getSignature(self::SECRET_SALT, self::SECRET_SALT);
	}

	/**
	 * @throws SecurityException
	 */
	private function cipher(): Cipher
	{
		return $this->cipher ??= new Cipher();
	}

	private function signer(): Signer
	{
		return $this->signer ??= new Signer();
	}

	/**
	 * After the element that preceded it, when that one is still in the section; otherwise where it stood.
	 *
	 * @param list<mixed> $elements
	 * @param array{element: mixed, after: ?string, index: int} $entry
	 */
	private static function placeOf(array $elements, array $entry): int
	{
		$after = $entry['after'] ?? null;
		if ($after !== null)
		{
			foreach ($elements as $index => $element)
			{
				if (is_array($element) && self::nameOf($element) === $after)
				{
					return $index + 1;
				}
			}
		}

		return min(max((int)$entry['index'], 0), count($elements));
	}

	/**
	 * Applies the map to every section of a layout, whether the sections stand in columns or on their own.
	 *
	 * @param array<int|string, mixed> $items
	 * @param callable(array<string, mixed>): array<string, mixed> $map
	 * @return array<int|string, mixed>
	 */
	private static function mapSections(array $items, callable $map): array
	{
		foreach ($items as $key => $item)
		{
			if (!is_array($item))
			{
				continue;
			}

			if (($item['type'] ?? '') === self::TYPE_SECTION)
			{
				$items[$key] = $map($item);
			}
			elseif (is_array($item['elements'] ?? null))
			{
				$items[$key]['elements'] = self::mapSections($item['elements'], $map);
			}
		}

		return $items;
	}

	/**
	 * @param array<string, mixed> $section
	 * @return list<mixed>
	 */
	private static function elementsOf(array $section): array
	{
		return is_array($section['elements'] ?? null) ? array_values($section['elements']) : [];
	}

	private static function nameOf(mixed $element): string
	{
		return is_array($element) ? (string)($element['name'] ?? '') : '';
	}
}
