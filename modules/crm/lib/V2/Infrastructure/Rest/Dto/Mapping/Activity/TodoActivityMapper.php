<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Dto\Mapping\Activity;

use Bitrix\Crm\V2\Infrastructure\Rest\Dto\Activity\ActivityDto;
use Bitrix\Crm\V2\Infrastructure\Rest\Dto\Activity\TodoActivityDto;
use Bitrix\Crm\V2\Infrastructure\Rest\Dto\Activity\TodoCalendarDto;
use Bitrix\Crm\V2\Infrastructure\Rest\Dto\Item\Common\ItemIdentifierDto;
use Bitrix\Crm\V2\Internal\Entity\Activity\Activity;
use Bitrix\Crm\V2\Internal\Integration\Rest\File\FileDtoConverter;
use Bitrix\Crm\V2\Internal\Service\Activity\Todo\TodoSection;
use Bitrix\Crm\V2\Public\Command\Activity\Todo\TodoActivityData;
use Bitrix\Crm\V2\Public\Command\Activity\Todo\TodoCalendarData;
use Bitrix\Crm\V2\Public\Command\Activity\Todo\TodoFilesData;
use Bitrix\Main\Error;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Validation\Group\ValidationGroup;
use Bitrix\Rest\V3\Attribute\RequiredGroup;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Dto\DtoValidatorHelper;
use Bitrix\Rest\V3\Exception\Validation\InvalidFileException;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;
use Bitrix\Rest\V3\Interaction\Request\Request;
use Bitrix\Rest\V3\Realisation\Dto\FileDto;
use Bitrix\Rest\V3\Realisation\FileDtoProcessor;
use Bitrix\Rest\V3\Structure\FieldsConverter;
use Bitrix\Rest\V3\Structure\FieldsStructure;

/**
 * Translates {@see TodoActivityDto} both ways: the `fields` of a write into {@see TodoActivityData}, and a to-do
 * the provider read into the answer.
 *
 * A write tells three states of a field apart: a missing field and `null` leave it as it is, any other value,
 * `[]` included, is written.
 */
final class TodoActivityMapper
{
	private const FILES = 'files';
	private const CALENDAR = 'calendar';
	private const UPLOAD = 'upload';
	private const ID = 'id';

	/** What a kept file may carry besides its id: the fields a read answers it with. */
	private const KEPT_FILE_FIELDS = ['id', 'name', 'url', 'downloadUrl'];

	/**
	 * Checks the shape of the `fields` of a write by the attributes of {@see TodoActivityDto} for the group of the
	 * action. A null is the absence of the field, so it is not checked; `files` is checked element by element when
	 * it is read, since an element kept by its id is not an upload.
	 *
	 * @param string $group `add` or `update`
	 */
	public static function validate(FieldsStructure $fields, string $group, Request $request): void
	{
		$items = self::withoutNulls($fields->getItems());
		unset($items[self::FILES]);
		if (is_array($items[self::CALENDAR] ?? null))
		{
			$items[self::CALENDAR] = self::withoutNulls($items[self::CALENDAR]);
		}

		FieldsStructure::create($items, TodoActivityDto::class, $request)->convertToDto($group);
	}

	/**
	 * Whether the `fields` of a write carry a file to upload.
	 */
	public static function hasUploads(array $rawFields): bool
	{
		foreach (is_array($rawFields[self::FILES] ?? null) ? $rawFields[self::FILES] : [] as $file)
		{
			if (is_array($file) && array_key_exists(self::UPLOAD, $file))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * The data of a write out of its `fields`, checked by {@see validate()} already. Every upload is sent to the
	 * processor, which keeps it as a temporary file the command stores.
	 *
	 * @param array<string, mixed> $rawFields {@see FieldsStructure::getItems()}
	 * @throws RequestValidationException for an element of `files` that is neither an upload nor a kept file
	 */
	public function toData(array $rawFields, FileDtoProcessor $files): TodoActivityData
	{
		$data = new TodoActivityData();
		$value = static fn(string $name): mixed => $rawFields[$name] ?? null;

		if ($value(TodoActivityData::OWNER_ID) !== null)
		{
			$data = $data->withOwnerId((int)$value(TodoActivityData::OWNER_ID));
		}
		if ($value(TodoActivityData::SUBJECT) !== null)
		{
			$data = $data->withSubject((string)$value(TodoActivityData::SUBJECT));
		}
		if ($value(TodoActivityData::DESCRIPTION) !== null)
		{
			$data = $data->withDescription((string)$value(TodoActivityData::DESCRIPTION));
		}
		$deadlineTime = self::dateTimeOf($value(TodoActivityData::DEADLINE_TIME));
		if ($deadlineTime !== null)
		{
			$data = $data->withDeadlineTime($deadlineTime);
		}
		if ($value(TodoActivityData::ASSIGNED_BY_ID) !== null)
		{
			$data = $data->withAssignedById((int)$value(TodoActivityData::ASSIGNED_BY_ID));
		}
		if ($value(TodoActivityData::IS_IMPORTANT) !== null)
		{
			$data = $data->withImportant((bool)$value(TodoActivityData::IS_IMPORTANT));
		}
		if (is_array($value(TodoActivityData::BINDINGS)))
		{
			$data = $data->withBindings(self::pairsOf($value(TodoActivityData::BINDINGS)));
		}
		if ($value(TodoActivityData::COLOR_ID) !== null)
		{
			$data = $data->withColorId((string)$value(TodoActivityData::COLOR_ID));
		}
		if (is_array($value(TodoActivityData::PING_OFFSETS)))
		{
			$data = $data->withPingOffsets($value(TodoActivityData::PING_OFFSETS));
		}
		if (is_array($value(TodoActivityData::CLIENTS)))
		{
			$data = $data->withClients(self::pairsOf($value(TodoActivityData::CLIENTS)));
		}
		if ($value(TodoActivityData::ADDRESS) !== null)
		{
			$data = $data->withAddress((string)$value(TodoActivityData::ADDRESS));
		}
		if ($value(TodoActivityData::LINK) !== null)
		{
			$data = $data->withLink((string)$value(TodoActivityData::LINK));
		}
		if (is_array($value(TodoActivityData::CALENDAR)))
		{
			$data = $data->withCalendar(self::calendarOf($value(TodoActivityData::CALENDAR)));
		}
		if (is_array($value(TodoActivityData::FILES)))
		{
			$data = $data->withFiles(self::filesOf($value(TodoActivityData::FILES), $files));
		}

		return $data;
	}

	/**
	 * The answer of a to-do: the fields of the base contract as {@see ActivityDtoMapper} and
	 * {@see ActivityCollectionMapper} answer them, and the fields of the section the select names. `ownerId` is
	 * never answered.
	 *
	 * @param string[] $select names of the published fields; an empty one means the set answered by default.
	 * @param array<string, string[]> $nested the fields asked of each nested shape, by its name.
	 */
	public function toDto(
		Activity $activity,
		?array $files,
		?TodoSection $section,
		array $select = [],
		array $nested = [],
	): TodoActivityDto
	{
		$base = (new ActivityDtoMapper())->map($activity, $select);
		(new ActivityCollectionMapper())->fill($base, $activity, $files, $select, $nested);

		$dto = new TodoActivityDto();
		foreach ((new \ReflectionClass(ActivityDto::class))->getProperties(\ReflectionProperty::IS_PUBLIC) as $property)
		{
			if ($property->isStatic() || !$property->isInitialized($base))
			{
				continue;
			}

			$name = $property->getName();
			$dto->{$name} = $name === TodoActivityData::BINDINGS
				? self::identifiersOf($base->bindings)
				: $base->{$name}
			;
		}

		if ($section !== null)
		{
			$this->fillSection($dto, $section, $select, $nested);
		}

		return $dto;
	}

	/**
	 * @param string[] $select
	 * @param array<string, string[]> $nested
	 */
	private function fillSection(TodoActivityDto $dto, TodoSection $section, array $select, array $nested): void
	{
		$selected = $select === [] ? null : array_fill_keys($select, true);
		$isSelected = static fn(string $name): bool => $selected === null || isset($selected[$name]);

		if ($isSelected('colorId'))
		{
			$dto->colorId = $section->colorId;
		}
		if ($isSelected('pingOffsets'))
		{
			$dto->pingOffsets = array_values(array_map('intval', $section->pingOffsets));
		}
		if ($isSelected('clients'))
		{
			$clients = new DtoCollection(ItemIdentifierDto::class);
			foreach ($section->clients as $client)
			{
				$element = new ItemIdentifierDto();
				NestedFieldProjection::assign($element, $client, $nested['clients'] ?? null);
				$clients->add($element);
			}
			$dto->clients = $clients;
		}
		if ($isSelected('address'))
		{
			$dto->address = $section->address;
		}
		if ($isSelected('link'))
		{
			$dto->link = $section->link;
		}
		if ($isSelected('calendarEventId'))
		{
			$dto->calendarEventId = $section->calendarEventId;
		}
		if ($isSelected('isOverlappingEvent'))
		{
			$dto->isOverlappingEvent = $section->isOverlappingEvent;
		}
		if ($isSelected('calendar'))
		{
			$calendar = null;
			if ($section->calendar !== null)
			{
				$calendar = new TodoCalendarDto();
				NestedFieldProjection::assign($calendar, [
					'sectionId' => $section->calendar->sectionId,
					'startTime' => $section->calendar->startTime,
					'endTime' => $section->calendar->endTime,
					'attendeesId' => array_values(array_map('intval', $section->calendar->attendeesId)),
					'locationId' => $section->calendar->locationId,
					'hostId' => $section->calendar->hostId,
				], $nested['calendar'] ?? null);
			}
			$dto->calendar = $calendar;
		}
	}

	private static function identifiersOf(DtoCollection $bindings): DtoCollection
	{
		$identifiers = new DtoCollection(ItemIdentifierDto::class);
		foreach ($bindings as $binding)
		{
			$identifier = new ItemIdentifierDto();
			foreach ($binding->toArray(true) as $name => $value)
			{
				$identifier->{$name} = $value;
			}
			$identifiers->add($identifier);
		}

		return $identifiers;
	}

	private static function withoutNulls(array $values): array
	{
		return array_filter($values, static fn(mixed $value): bool => $value !== null);
	}

	private static function dateTimeOf(mixed $value): ?DateTime
	{
		if ($value === null || $value instanceof DateTime)
		{
			return $value;
		}

		$converted = FieldsConverter::convertValueByType(DateTime::class, $value);

		return $converted instanceof DateTime ? $converted : null;
	}

	/**
	 * @return array<array{0: int, 1: int}>
	 */
	private static function pairsOf(array $identifiers): array
	{
		$pairs = [];
		foreach ($identifiers as $identifier)
		{
			$pairs[] = [(int)($identifier['entityTypeId'] ?? 0), (int)($identifier['entityId'] ?? 0)];
		}

		return $pairs;
	}

	private static function calendarOf(array $calendar): TodoCalendarData
	{
		$data = new TodoCalendarData();
		if (($calendar[TodoCalendarData::SECTION_ID] ?? null) !== null)
		{
			$data = $data->withSectionId((int)$calendar[TodoCalendarData::SECTION_ID]);
		}
		$startTime = self::dateTimeOf($calendar[TodoCalendarData::START_TIME] ?? null);
		if ($startTime !== null)
		{
			$data = $data->withStartTime($startTime);
		}
		$endTime = self::dateTimeOf($calendar[TodoCalendarData::END_TIME] ?? null);
		if ($endTime !== null)
		{
			$data = $data->withEndTime($endTime);
		}
		if (is_array($calendar[TodoCalendarData::ATTENDEES_ID] ?? null))
		{
			$data = $data->withAttendeesId(array_map('intval', $calendar[TodoCalendarData::ATTENDEES_ID]));
		}
		if (($calendar[TodoCalendarData::LOCATION_ID] ?? null) !== null)
		{
			$data = $data->withLocationId((string)$calendar[TodoCalendarData::LOCATION_ID]);
		}

		return $data;
	}

	/**
	 * A refused element removes the files uploaded before it: nobody else knows their tokens, and the processor
	 * would make them persistent.
	 *
	 * @throws RequestValidationException
	 */
	private static function filesOf(array $files, FileDtoProcessor $processor): TodoFilesData
	{
		$keptIds = [];
		$tokens = [];
		try
		{
			foreach (array_values($files) as $index => $file)
			{
				$path = self::FILES . '.' . $index;
				if (is_array($file) && array_key_exists(self::UPLOAD, $file))
				{
					$tokens[] = self::upload($file, $path, $processor);

					continue;
				}

				$id = is_array($file) ? self::keptIdOf($file) : null;
				if ($id === null)
				{
					throw new RequestValidationException([
						new Error('A file is either an upload or {"id"} of a file of the to-do.', $path),
					]);
				}
				$keptIds[] = $id;
			}
		}
		catch (\Throwable $refusal)
		{
			if ($tokens !== [])
			{
				$processor->uploader->getPendingFiles($tokens)->remove();
			}

			throw $refusal;
		}

		return new TodoFilesData($keptIds, $tokens);
	}

	private static function keptIdOf(array $file): ?int
	{
		$id = $file[self::ID] ?? null;
		if (array_diff(array_keys($file), self::KEPT_FILE_FIELDS) !== [])
		{
			return null;
		}
		if (is_string($id) && preg_match('/^[1-9]\d*$/', $id))
		{
			$id = (int)$id;
		}

		return is_int($id) && $id > 0 ? $id : null;
	}

	/**
	 * @return string the token of the temporary file
	 * @throws RequestValidationException
	 */
	private static function upload(array $file, string $path, FileDtoProcessor $processor): string
	{
		$dto = FileDtoConverter::convert([self::UPLOAD => $file[self::UPLOAD]], $path);
		$validation = DtoValidatorHelper::validate($dto, ValidationGroup::create(RequiredGroup::Add));
		if (!$validation->isSuccess())
		{
			$errors = [];
			foreach ($validation->getErrors() as $error)
			{
				$code = $error->getCode();
				$errors[] = new Error(
					$error->getLocalizableMessage() ?? $error->getMessage(),
					is_string($code) && $code !== '' ? $path . '.' . $code : $path,
				);
			}

			throw new RequestValidationException($errors);
		}
		if (($dto->upload->url ?? null) !== null)
		{
			// as for the files of the items: no server-side fetch of a URL the client names
			throw new RequestValidationException([
				new Error('URL file uploads are temporarily unavailable.', $path . '.upload.url'),
			]);
		}

		try
		{
			$processor->processDto($dto);
		}
		catch (InvalidFileException $exception)
		{
			$errors = [];
			foreach ($exception->output()['validation'] ?? [] as $item)
			{
				$errors[] = new Error(
					is_string($item['message'] ?? null) ? $item['message'] : $exception->getMessage(),
					$path,
				);
			}

			throw new RequestValidationException($errors ?: [new Error($exception->getMessage(), $path)]);
		}

		return (string)$dto->upload->getResult()?->getToken();
	}
}
