<?php

namespace Bitrix\UI\DataGrid\UserField;

use Bitrix\Highloadblock\HighloadBlockTable;
use Bitrix\Iblock\SectionTable;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Bitrix\Main\Text\HtmlFilter;
use Bitrix\Main\Type\Date;
use Bitrix\Main\UserField\Types\BaseType;
use Bitrix\Main\UI\Viewer\ItemAttributes;
use Bitrix\Main\UserTable;
use Bitrix\UI\DataGrid\CellType;
use Bitrix\UI\DataGrid\EnumOption;
use Bitrix\UI\DataGrid\Field;
use Bitrix\UI\DataGrid\FieldFilter;
use Bitrix\UI\DataGrid\ImageResizer;
use Bitrix\UI\DataGrid\LabelStyle;
use Bitrix\UI\DataGrid\MoneyFormat;
use Bitrix\UI\DataGrid\UserType;
use Bitrix\UI\DataGrid\UserTypeResolver;
use Bitrix\UI\DataGrid\Value;

/**
 * Columns and cell values of user fields (the arrays of CUserTypeManager::GetUserFields).
 * Types without a cell of their own are shown as plain text: the public text of the field,
 * cleared of markup, since the grid never passes HTML to the client. The text of a string and of
 * an address, the people, the files and the CRM items and iblock elements a page refers to are
 * made here and loaded for the whole page ({@see preload()}) rather than by a component per value.
 * A directory of a hlblock or an iblock section field longer than {@see MAX_OPTIONS} is not listed in the schema:
 * such a field is a text column with the names of the elements of a page, and the grid offers no choice of its values.
 */
final class UserFieldMapper
{
	private const TYPES = [
		'string' => CellType::Text,
		'string_formatted' => CellType::Text,
		'address' => CellType::Text,
		'rich_text' => CellType::Text,
		'integer' => CellType::Number,
		'double' => CellType::Number,
		'boolean' => CellType::Boolean,
		'date' => CellType::Date,
		'datetime' => CellType::DateTime,
		'enumeration' => CellType::Enum,
		'crm_status' => CellType::Enum,
		'hlblock' => CellType::Enum,
		'iblock_section' => CellType::Enum,
		'iblock_element' => CellType::Link,
		'crm' => CellType::Link,
		'url' => CellType::Link,
		'employee' => CellType::User,
		'money' => CellType::Money,
		'file' => CellType::File,
		'disk_file' => CellType::File,
	];

	private const AVATAR_SIZE = 42;
	private const PREVIEW_SIZE = 64;
	private const MAX_OPTIONS = 200;

	/** @var array<string, EnumOption[]> */
	private array $options = [];
	/** @var array<string, bool> whether the directory of a hlblock or a section field is too long, by field name */
	private array $longDirectories = [];
	/** @var array<string, array<int, string>> names of the elements of long directories by field name and id */
	private array $directoryElements = [];
	/**
	 * The people of employee fields, shared by the mappers of a hit (a list maps the fields of several entities).
	 *
	 * @var array<int, array{name: string, avatar: ?string, url: string, type: ?UserType, position: ?string}>
	 */
	private static array $users = [];
	/** @var array<int, \Bitrix\Disk\AttachedObject> the attached files of Disk preloaded for the page, by id */
	private array $attachedObjects = [];
	/** @var array<int, array> the rows of b_file of the preloaded attached files, by file id */
	private array $diskFiles = [];
	/** @var array<int, array|false> the rows of b_file of the files of file fields with their SRC, false for none */
	private array $files = [];
	/** @var array<int, array<int, string|false>> titles of CRM items by type and id, false for a hidden one */
	private array $crmTitles = [];
	/** @var array<string, array<int, string>> names of the iblock elements of a page by field name and id */
	private array $iblockElements = [];

	public function getType(array $userField): CellType
	{
		if ($this->isLongDirectory($userField))
		{
			return CellType::Text;
		}

		$type = self::TYPES[$userField['USER_TYPE_ID'] ?? ''] ?? CellType::Text;

		return $type === CellType::User && $this->isMultiple($userField) ? CellType::Users : $type;
	}

	/**
	 * @param FieldFilter|null $filter the page filter field of the user field, when a click on a value narrows the list by it
	 */
	public function toField(array $userField, ?int $width = null, ?FieldFilter $filter = null): Field
	{
		$type = $this->getType($userField);

		return new Field(
			(string)$userField['FIELD_NAME'],
			$this->getTitle($userField),
			$type,
			width: $width,
			options: $type === CellType::Enum ? $this->getOptions($userField) : [],
			multiple: $type !== CellType::Users && $this->isMultiple($userField),
			filter: $filter,
			// the files of a user field come with the attributes of ui.viewer (toValue), so they open in it
			viewer: $type === CellType::File,
		);
	}

	/**
	 * Loads what the values of a page refer to in one go: the people, the files, the CRM items,
	 * the iblock elements and the elements of long directories.
	 *
	 * @param array[] $userFields
	 * @param array[] $values raw values of the page, one array by field name for every row
	 */
	public function preload(array $userFields, array $values): void
	{
		$ids = ['employee' => [], 'disk_file' => [], 'file' => []];
		$crmIds = [];
		$elementIds = [];
		$directoryFields = [];
		$directoryIds = [];
		foreach ($userFields as $userField)
		{
			$type = $userField['USER_TYPE_ID'] ?? '';
			$name = (string)$userField['FIELD_NAME'];
			if ($this->isLongDirectory($userField))
			{
				$directoryFields[$name] = $userField;
				$directoryIds[$name] = [];
			}
			elseif (!isset($ids[$type]) && $type !== 'crm' && $type !== 'iblock_element')
			{
				continue;
			}

			foreach ($values as $rowValues)
			{
				foreach ((array)($rowValues[$name] ?? []) as $value)
				{
					if ($type === 'crm')
					{
						[$entityTypeId, $id] = $this->parseCrmValue($userField, $value) ?? [0, 0];
						if ($id > 0)
						{
							$crmIds[$entityTypeId][$id] = $id;
						}
					}
					elseif ($type === 'iblock_element')
					{
						$elementIds[$name][] = (int)$value;
					}
					elseif (isset($directoryFields[$name]))
					{
						$directoryIds[$name][] = (int)$value;
					}
					else
					{
						$ids[$type][] = (int)$value;
					}
				}
			}
		}

		$this->loadUsers(array_diff(array_unique(array_filter($ids['employee'])), array_keys(self::$users)));
		$this->loadAttachedObjects(array_diff(array_unique(array_filter($ids['disk_file'])), array_keys($this->attachedObjects)));
		$this->loadFiles(array_diff(array_unique(array_filter($ids['file'])), array_keys($this->files)));
		$this->loadCrmTitles($crmIds);
		foreach ($elementIds as $name => $fieldElementIds)
		{
			$this->loadIblockElements($userFields[$name] ?? $this->findField($userFields, $name), $fieldElementIds);
		}

		foreach ($directoryIds as $name => $fieldElementIds)
		{
			$this->loadDirectoryElements($directoryFields[$name], $fieldElementIds);
		}
	}

	public function toValue(array $userField, mixed $raw): mixed
	{
		if (!$this->isMultiple($userField))
		{
			return $this->toSingleValue($userField, $raw);
		}

		$single = ['MULTIPLE' => 'N'] + $userField;
		$values = [];
		foreach ((array)$raw as $item)
		{
			$value = $this->toSingleValue($single, $item);
			if ($value !== null)
			{
				$values[] = $value;
			}
		}

		return $values;
	}

	private function toSingleValue(array $userField, mixed $raw): mixed
	{
		if ($raw === null || $raw === '' || $raw === false)
		{
			return ($userField['USER_TYPE_ID'] ?? '') === 'boolean' && $raw === false ? false : null;
		}

		if ($this->isLongDirectory($userField))
		{
			return $this->getDirectoryElementName($userField, (int)$raw);
		}

		return match (self::TYPES[$userField['USER_TYPE_ID'] ?? ''] ?? CellType::Text)
		{
			CellType::Number => ($userField['USER_TYPE_ID'] === 'integer') ? (int)$raw : (float)$raw,
			CellType::Boolean => (bool)(int)$raw,
			CellType::Date, CellType::DateTime => $this->toTimestamp($raw),
			CellType::Enum => $this->toEnum($userField, $raw),
			CellType::Link => $this->toLink($userField, $raw),
			CellType::User => $this->toUser((int)$raw),
			CellType::Money => $this->toMoney((string)$raw),
			CellType::File => $this->toFile($userField, $raw),
			default => $this->toText($userField, $raw),
		};
	}

	private function isMultiple(array $userField): bool
	{
		return ($userField['MULTIPLE'] ?? 'N') === 'Y';
	}

	private function getTitle(array $userField): string
	{
		foreach (['LIST_COLUMN_LABEL', 'EDIT_FORM_LABEL'] as $key)
		{
			$label = $userField[$key] ?? '';
			if (is_array($label))
			{
				$label = $label[LANGUAGE_ID] ?? reset($label) ?: '';
			}

			if ((string)$label !== '')
			{
				return (string)$label;
			}
		}

		return (string)$userField['FIELD_NAME'];
	}

	/**
	 * @return EnumOption[]
	 */
	private function getOptions(array $userField): array
	{
		$name = (string)$userField['FIELD_NAME'];
		if (isset($this->options[$name]))
		{
			return $this->options[$name];
		}

		$options = [];
		$className = $userField['USER_TYPE']['CLASS_NAME'] ?? '';
		$list = ($userField['USER_TYPE_ID'] === 'enumeration')
			? \CUserFieldEnum::GetList(['SORT' => 'ASC'], ['USER_FIELD_ID' => $userField['ID']])
			: (is_callable([$className, 'getList']) ? $className::getList($userField) : null);

		while ($list && ($row = $list->Fetch()))
		{
			$id = (string)($row['ID'] ?? '');
			if ($id !== '')
			{
				$options[] = new EnumOption($id, (string)($row['VALUE'] ?? $row['NAME'] ?? $id), LabelStyle::TintedNoAccent);
			}
		}

		return $this->options[$name] = $options;
	}

	private function toEnum(array $userField, mixed $raw): array
	{
		$id = (string)$raw;
		foreach ($this->getOptions($userField) as $option)
		{
			if ($option->id === $id)
			{
				return Value::enum($option);
			}
		}

		$text = $this->toText($userField, $raw) ?? $id;

		return Value::enum(new EnumOption($id, $text, LabelStyle::TintedNoAccent));
	}

	private function toLink(array $userField, mixed $raw): ?array
	{
		if ($userField['USER_TYPE_ID'] === 'url')
		{
			$url = (string)$raw;

			return preg_match('#^(https?://|/)#i', $url) ? Value::link($url, $url) : ['text' => $url];
		}

		$text = match ($userField['USER_TYPE_ID'])
		{
			'crm' => $this->getCrmTitle($userField, $raw),
			'iblock_element' => $this->getIblockElementName($userField, (int)$raw),
			default => $this->getPublicText($userField, $raw),
		};

		return $text === '' ? null : ['text' => $text];
	}

	/**
	 * The title of a CRM item, as the public text of the field gives it, for the user who may read the item;
	 * an item the user may not read shows the hidden title of its type, a deleted one nothing.
	 */
	private function getCrmTitle(array $userField, mixed $raw): string
	{
		[$entityTypeId, $id] = $this->parseCrmValue($userField, $raw) ?? [0, 0];
		if ($id <= 0 || !Loader::includeModule('crm'))
		{
			return '';
		}

		if (!array_key_exists($id, $this->crmTitles[$entityTypeId] ?? []))
		{
			$this->loadCrmTitles([$entityTypeId => [$id]]);
		}

		$title = $this->crmTitles[$entityTypeId][$id] ?? '';
		if ($title === false)
		{
			return (string)\CCrmEntitySelectorHelper::getHiddenTitle(\CCrmOwnerType::ResolveName($entityTypeId));
		}

		return self::clearText(HtmlFilter::encode($title));
	}

	/**
	 * The type and the id of a CRM item a value of a CRM field keeps: a number is an item of the first
	 * type the field takes, a prefixed id such as D_5 is one of the type of the prefix, when the field takes it.
	 *
	 * @return array{int, int}|null
	 */
	private function parseCrmValue(array $userField, mixed $value): ?array
	{
		if (!is_scalar($value) || (string)$value === '' || !Loader::includeModule('crm'))
		{
			return null;
		}

		$entityTypeIds = [];
		foreach ((array)($userField['SETTINGS'] ?? []) as $entityTypeName => $flag)
		{
			if ($entityTypeName === \CCrmOwnerType::CommonDynamicName && is_array($flag))
			{
				foreach ($flag as $dynamicTypeId => $dynamicFlag)
				{
					if (is_string($dynamicFlag) && mb_strtoupper($dynamicFlag) === 'Y')
					{
						$entityTypeIds[(int)$dynamicTypeId] = true;
					}
				}
			}
			elseif (is_string($flag) && mb_strtoupper($flag) === 'Y')
			{
				$entityTypeIds[(int)\CCrmOwnerType::ResolveID($entityTypeName)] = true;
			}
		}

		if (is_numeric($value))
		{
			return empty($entityTypeIds) ? null : [(int)array_key_first($entityTypeIds), (int)$value];
		}

		$parts = explode('_', (string)$value);
		if (count($parts) <= 1)
		{
			return null;
		}

		$entityTypeId = (int)\CCrmOwnerTypeAbbr::ResolveTypeID($parts[0]);

		return isset($entityTypeIds[$entityTypeId]) ? [$entityTypeId, (int)$parts[1]] : null;
	}

	/**
	 * Titles of CRM items, a query for every type with the permissions of the current user, and another one
	 * without them for the items the user may not read, to tell them from the deleted ones.
	 *
	 * @param array<int, int[]> $ids item ids by type
	 */
	private function loadCrmTitles(array $ids): void
	{
		if (empty($ids) || !Loader::includeModule('crm'))
		{
			return;
		}

		foreach ($ids as $entityTypeId => $entityIds)
		{
			$entityIds = array_values(array_diff(
				array_unique(array_map('intval', $entityIds)),
				array_keys($this->crmTitles[$entityTypeId] ?? []),
			));
			if (empty($entityIds) || $entityTypeId <= 0)
			{
				continue;
			}

			$infos = array_fill_keys($entityIds, []);
			\CCrmOwnerType::PrepareEntityInfoBatch($entityTypeId, $infos, true);
			$hiddenIds = [];
			foreach ($infos as $id => $info)
			{
				if (isset($info['TITLE']))
				{
					// a lead without a name of its own is called by its contact person
					$title = (string)$info['TITLE'];
					$this->crmTitles[$entityTypeId][$id] = $title !== '' ? $title : (string)($info['LEGEND'] ?? '');
				}
				else
				{
					$hiddenIds[$id] = [];
				}
			}

			if (!empty($hiddenIds))
			{
				\CCrmOwnerType::PrepareEntityInfoBatch($entityTypeId, $hiddenIds, false);
				foreach ($hiddenIds as $id => $info)
				{
					$this->crmTitles[$entityTypeId][$id] = isset($info['TITLE']) ? false : '';
				}
			}
		}
	}

	/**
	 * The name of an iblock element as the public text of the field gives it: the caption of no value
	 * for an element that is gone or that the user may not read.
	 */
	private function getIblockElementName(array $userField, int $id): string
	{
		$name = (string)$userField['FIELD_NAME'];
		if (!isset($this->iblockElements[$name][$id]))
		{
			$this->loadIblockElements($userField, [$id]);
		}

		return self::clearText($this->iblockElements[$name][$id] ?? '');
	}

	/**
	 * Names of the iblock elements of a page, one query by the field the way its public text reads them.
	 *
	 * @param int[] $ids
	 */
	private function loadIblockElements(?array $userField, array $ids): void
	{
		$ids = array_values(array_unique(array_filter($ids, static fn(int $id) => $id > 0)));
		if ($userField === null || empty($ids) || !Loader::includeModule('iblock'))
		{
			return;
		}

		$name = (string)$userField['FIELD_NAME'];
		$elementIds = array_values(array_diff($ids, array_keys($this->iblockElements[$name] ?? [])));
		if (empty($elementIds))
		{
			return;
		}

		$field = $userField;
		\Bitrix\Iblock\UserField\Types\ElementType::getEnumList($field, [
			'mode' => \Bitrix\Main\UserField\Types\BaseType::MODE_VIEW,
			'VALUE' => $elementIds,
		]);
		$names = (array)($field['USER_TYPE']['FIELDS'] ?? []);
		$emptyCaption = \Bitrix\Iblock\UserField\Types\ElementType::getEmptyCaption($userField);
		foreach ($elementIds as $id)
		{
			$this->iblockElements[$name][$id] = isset($names[$id])
				? HtmlFilter::encode((string)$names[$id])
				: $emptyCaption;
		}
	}

	/**
	 * Whether the directory of a hlblock or an iblock section field has more elements than the schema lists:
	 * they are counted up to the limit, a long directory is never read in full.
	 */
	private function isLongDirectory(array $userField): bool
	{
		$type = $userField['USER_TYPE_ID'] ?? '';
		if ($type !== 'hlblock' && $type !== 'iblock_section')
		{
			return false;
		}

		$name = (string)$userField['FIELD_NAME'];
		if (!isset($this->longDirectories[$name]))
		{
			$query = $type === 'hlblock' ? $this->getHlblockQuery($userField) : $this->getSectionQuery($userField);
			$count = $query === null
				? 0
				: count($query->setSelect(['ID'])->setLimit(self::MAX_OPTIONS + 1)->fetchAll())
			;
			$this->longDirectories[$name] = $count > self::MAX_OPTIONS;
		}

		return $this->longDirectories[$name];
	}

	private function getHlblockQuery(array $userField): ?\Bitrix\Main\ORM\Query\Query
	{
		$hlblockId = (int)($userField['SETTINGS']['HLBLOCK_ID'] ?? 0);
		$hlblock = $hlblockId > 0 && Loader::includeModule('highloadblock')
			? HighloadBlockTable::resolveHighloadblock($hlblockId)
			: null;

		return $hlblock === null ? null : HighloadBlockTable::compileEntity($hlblock)->getDataClass()::query();
	}

	/**
	 * The sections the field lists, as CIBlockSectionEnum::getTreeList selects them.
	 */
	private function getSectionQuery(array $userField): ?\Bitrix\Main\ORM\Query\Query
	{
		$iblockId = (int)($userField['SETTINGS']['IBLOCK_ID'] ?? 0);
		if ($iblockId <= 0 || !Loader::includeModule('iblock'))
		{
			return null;
		}

		$query = SectionTable::query()->where('IBLOCK_ID', $iblockId);
		if (($userField['SETTINGS']['ACTIVE_FILTER'] ?? 'N') === 'Y')
		{
			$query->where('GLOBAL_ACTIVE', true);
		}

		return $query;
	}

	/**
	 * The name of an element of a long directory as the field shows it, none for an element that is gone.
	 */
	private function getDirectoryElementName(array $userField, int $id): ?string
	{
		$name = (string)$userField['FIELD_NAME'];
		if (!isset($this->directoryElements[$name][$id]))
		{
			$this->loadDirectoryElements($userField, [$id]);
		}

		$text = $this->directoryElements[$name][$id] ?? '';

		return $text === '' ? null : $text;
	}

	/**
	 * Names of the elements of a long directory a page refers to, one query by their ids the way the field
	 * reads the elements it shows.
	 *
	 * @param int[] $ids
	 */
	private function loadDirectoryElements(array $userField, array $ids): void
	{
		$name = (string)$userField['FIELD_NAME'];
		$elementIds = array_values(array_diff(
			array_unique(array_filter($ids, static fn(int $id) => $id > 0)),
			array_keys($this->directoryElements[$name] ?? []),
		));
		$className = $userField['USER_TYPE']['CLASS_NAME'] ?? '';
		if (empty($elementIds) || !is_callable([$className, 'getEnumList']))
		{
			return;
		}

		$field = $userField;
		$className::getEnumList($field, ['mode' => BaseType::MODE_VIEW, 'VALUE' => $elementIds]);
		$names = (array)($field['USER_TYPE']['FIELDS'] ?? []);
		// the names of sections come unescaped, as in the options of a short directory
		$isSection = $userField['USER_TYPE_ID'] === 'iblock_section';
		foreach ($elementIds as $id)
		{
			$text = isset($names[$id]) ? (string)$names[$id] : '';
			$this->directoryElements[$name][$id] = self::clearText($isSection ? HtmlFilter::encode($text) : $text);
		}
	}

	/**
	 * @param array[] $userFields
	 */
	private function findField(array $userFields, string $name): ?array
	{
		foreach ($userFields as $userField)
		{
			if (($userField['FIELD_NAME'] ?? null) === $name)
			{
				return $userField;
			}
		}

		return null;
	}

	private function toUser(int $id): ?array
	{
		if ($id <= 0)
		{
			return null;
		}

		if (!isset(self::$users[$id]))
		{
			$this->loadUsers([$id]);
		}

		$user = self::$users[$id] ?? null;

		return $user
			? Value::user($id, $user['name'], $user['avatar'], $user['url'], $user['type'], $user['position'])
			: null;
	}

	/**
	 * A money value is kept as "amount|currency".
	 */
	private function toMoney(string $raw): ?array
	{
		[$amount, $currency] = array_pad(explode('|', $raw, 2), 2, '');
		if ($amount === '')
		{
			return null;
		}

		return MoneyFormat::toValue((float)$amount, $currency);
	}

	private function toFile(array $userField, mixed $raw): ?array
	{
		if ($userField['USER_TYPE_ID'] === 'disk_file')
		{
			return $this->toDiskFile($userField, $raw);
		}

		$id = (int)$raw;
		if (!array_key_exists($id, $this->files))
		{
			$this->files[$id] = \CFile::GetFileArray($id) ?: false;
		}

		$file = $this->files[$id];
		if (!$file)
		{
			return null;
		}

		$preview = null;
		if (\CFile::IsImage($file['ORIGINAL_NAME'], $file['CONTENT_TYPE']))
		{
			$resized = \CFile::ResizeImageGet($file, ['width' => self::PREVIEW_SIZE, 'height' => self::PREVIEW_SIZE]);
			$preview = $resized['src'] ?? null;
		}

		$viewer = ItemAttributes::tryBuildByFileData($file, (string)$file['SRC'])
			?->setTitle((string)$file['ORIGINAL_NAME'])
			->addAction(['type' => 'download'])
		;

		return Value::file(
			(string)$file['ORIGINAL_NAME'],
			(int)$file['FILE_SIZE'],
			(string)$file['SRC'],
			$preview,
			$viewer?->toVueBind(),
		);
	}

	private function toDiskFile(array $userField, mixed $raw): ?array
	{
		if (!Loader::includeModule('disk'))
		{
			$text = $this->getPublicText($userField, $raw);

			return $text === '' ? null : Value::file($text);
		}

		$attachedObject = $this->attachedObjects[(int)$raw] ?? \Bitrix\Disk\AttachedObject::loadById((int)$raw, ['OBJECT']);
		$file = $attachedObject?->getFile();
		if ($file === null)
		{
			return null;
		}

		$url = \Bitrix\Disk\Driver::getInstance()->getUrlManager()->getUrlUfController(
			'download',
			['attachedId' => $attachedObject->getId()],
		);
		// The attributes of Disk open a document in its own preview, not as a download.
		$fileData = $this->diskFiles[(int)$file->getFileId()] ?? null;
		$viewer = ($fileData !== null
			? \Bitrix\Disk\Ui\FileAttributes::tryBuildByFileData(
				[\Bitrix\Disk\Ui\FileAttributes::KEY_FILE_OBJECT => $file] + $fileData,
				$url,
			)
			: \Bitrix\Disk\Ui\FileAttributes::tryBuildByFileId($file->getFileId(), $url, $file)
		)
			->setObjectId($file->getId())
			->setAttachedObjectId($attachedObject->getId())
			->setTitle((string)$file->getName())
			->addAction(['type' => 'download'])
		;

		// A picture shows itself in the cell as a small copy, not as the original the cell would load for an icon.
		$preview = \Bitrix\Disk\TypeFile::isImage($file)
			? \Bitrix\Disk\UrlManager::getUrlToActionShowUfFile(
				$attachedObject->getId(),
				['width' => self::PREVIEW_SIZE, 'height' => self::PREVIEW_SIZE],
			)
			: null
		;

		return Value::file((string)$file->getName(), (int)$file->getSize(), $url, $preview, $viewer->toVueBind());
	}

	private function toTimestamp(mixed $raw): ?int
	{
		if ($raw instanceof Date)
		{
			return $raw->getTimestamp();
		}

		$timestamp = MakeTimeStamp((string)$raw);

		return $timestamp ?: null;
	}

	/**
	 * The text of a value as the user field shows it; "0" is a value too, only an empty text is none.
	 */
	private function toText(array $userField, mixed $raw): ?string
	{
		$text = match ($userField['USER_TYPE_ID'] ?? '')
		{
			// the public text of a string is the string itself, escaped
			'string' => self::clearText(HtmlFilter::encode(is_scalar($raw) ? (string)$raw : '')),
			'address' => $this->getAddressText($userField, $raw),
			default => $this->getPublicText($userField, $raw),
		};

		return $text === '' ? null : $text;
	}

	private function getPublicText(array $userField, mixed $raw): string
	{
		global $USER_FIELD_MANAGER;

		$text = $USER_FIELD_MANAGER->getPublicText(['VALUE' => $raw, 'MULTIPLE' => 'N'] + $userField);

		return self::clearText((string)$text);
	}

	/**
	 * The public text of an address: its description and its coordinates. The address an id refers to
	 * is not loaded, the description is kept in the value itself.
	 */
	private function getAddressText(array $userField, mixed $raw): string
	{
		$value = is_scalar($raw) ? (string)$raw : '';
		$addressType = \Bitrix\Fileman\UserField\Types\AddressType::class;
		if ($value === '' || !Loader::includeModule('fileman') || !class_exists($addressType))
		{
			return $value === '' ? '' : $this->getPublicText($userField, $raw);
		}

		if (str_contains($value, '|'))
		{
			[$description, $coordinates] = array_pad(explode('|', $value), 2, '');
			$coordinates = $coordinates !== '' && str_contains($coordinates, ';') ? explode(';', $coordinates) : '';
		}
		else
		{
			// a description in JSON is formatted by the location module, as the field does it
			Loader::includeModule('location');
			[$description, $coordinates] = $addressType::parseValue($value);
		}

		if ((string)$description === '')
		{
			return '';
		}

		return self::clearText(
			is_array($coordinates) ? sprintf('%s (%s)', $description, implode(', ', $coordinates)) : (string)$description
		);
	}

	/**
	 * The plain text of the markup of a public text.
	 */
	private static function clearText(string $html): string
	{
		return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
	}

	/**
	 * The attached files of Disk of a page and their rows of b_file in two queries, rather than two for
	 * every file the cells show.
	 *
	 * @param int[] $ids
	 */
	private function loadAttachedObjects(array $ids): void
	{
		if (empty($ids) || !Loader::includeModule('disk'))
		{
			return;
		}

		$fileIds = [];
		foreach (\Bitrix\Disk\AttachedObject::loadBatchById(array_values($ids), ['OBJECT']) as $attachedObject)
		{
			$this->attachedObjects[(int)$attachedObject->getId()] = $attachedObject;
			$fileId = (int)$attachedObject->getFile()?->getFileId();
			if ($fileId > 0)
			{
				$fileIds[] = $fileId;
			}
		}

		if (empty($fileIds))
		{
			return;
		}

		$files = \CFile::GetList([], ['@ID' => array_unique($fileIds)]);
		while ($file = $files->Fetch())
		{
			$this->diskFiles[(int)$file['ID']] = $file;
		}
	}

	/**
	 * The files of file fields of a page in one query, with the paths CFile::GetFileArray gives them.
	 *
	 * @param int[] $ids
	 */
	private function loadFiles(array $ids): void
	{
		if (empty($ids))
		{
			return;
		}

		$this->files += array_fill_keys($ids, false);
		$files = \CFile::GetList([], ['@ID' => array_values($ids)]);
		while ($file = $files->Fetch())
		{
			$file['SRC'] = \CFile::GetFileSRC($file);
			$this->files[(int)$file['ID']] = $file;
		}
	}

	/**
	 * @param int[] $ids
	 */
	private function loadUsers(array $ids): void
	{
		if (empty($ids))
		{
			return;
		}

		$nameFormat = \CSite::GetNameFormat(false);
		$urlTemplate = Option::get('intranet', 'path_user', SITE_DIR . 'company/personal/user/#USER_ID#/', SITE_ID);
		$types = (new UserTypeResolver())->resolve($ids);
		$users = UserTable::getList([
			'select' => ['ID', 'LOGIN', 'NAME', 'LAST_NAME', 'SECOND_NAME', 'PERSONAL_PHOTO', 'WORK_POSITION'],
			'filter' => ['@ID' => array_values($ids)],
		])->fetchAll();
		$avatars = (new ImageResizer(self::AVATAR_SIZE, self::AVATAR_SIZE))
			->resize(array_column($users, 'PERSONAL_PHOTO'))
		;
		foreach ($users as $user)
		{
			$id = (int)$user['ID'];
			self::$users[$id] = [
				'name' => (string)\CUser::FormatName($nameFormat, $user, true, false),
				'avatar' => $avatars[(int)$user['PERSONAL_PHOTO']] ?? null,
				'url' => str_replace('#USER_ID#', (string)$id, $urlTemplate),
				'type' => $types[$id] ?? null,
				'position' => $user['WORK_POSITION'] ?: null,
			];
		}
	}
}
