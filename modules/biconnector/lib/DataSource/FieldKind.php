<?php

namespace Bitrix\BIConnector\DataSource;

/**
 * Optional keys of a field description (`FIELDS[code]`) that tell row rules what the field holds.
 *
 * A field without the kind key is an ordinary one. A `department` field with an owner field means
 * "department of the employee from the owner field"; no other comparison mode exists.
 * An `employee` string field names the person in the format of the person format key; an `int` one holds the id.
 * The keys are not read by FieldDto, so they change neither the data output nor `?desc`.
 */
final class FieldKind
{
	public const KEY_KIND = 'FIELD_KIND';
	public const KEY_OWNER = 'OWNER_FIELD';
	public const KEY_PERSON_FORMAT = 'PERSON_FORMAT';

	public const EMPLOYEE = 'employee';
	public const DEPARTMENT = 'department';
	public const DICTIONARY = 'dictionary';

	public const PERSON_FORMAT_ID = 'id';
	// Non-empty first and last name joined by a space, as `concat_ws(' ', nullif(NAME, ''), nullif(LAST_NAME, ''))`.
	public const PERSON_FORMAT_NAME = 'name';
	// The same name headed by the id in brackets: `[5] Ivan Petrov`.
	public const PERSON_FORMAT_ID_NAME = 'id_name';
}
