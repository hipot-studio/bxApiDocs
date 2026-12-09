<?php

namespace Bitrix\UI\DataGrid;

enum CellType: string
{
	case Text = 'text';
	case Title = 'title';
	case Number = 'number';
	case Percent = 'percent';
	case Money = 'money';
	case Date = 'date';
	case DateTime = 'datetime';
	case Boolean = 'boolean';
	case Enum = 'enum';
	case User = 'user';
	case Users = 'users';
	case Link = 'link';
	case Tags = 'tags';
	case Phone = 'phone';
	case Email = 'email';
	case Stage = 'stage';
	case Deadline = 'deadline';
	case File = 'file';
	case Image = 'image';
	case Progress = 'progress';
	/** People as photos in two pills: the heads of a group, each with a crown, then its members. */
	case Avatars = 'avatars';
	/** Buttons of the row: two in the cell, the rest in a menu; the host of the grid runs them. */
	case Buttons = 'buttons';
	/** A state shown by a switch with a label and a caption; an editable field turns it in the cell. */
	case Switch = 'switch';
	/** A line of text and a quieter one under it, the photos of people before them. */
	case TwoLines = 'twolines';
	/** A cell a module draws with a client component of its own, named by the renderer of the field. */
	case Custom = 'custom';

	/**
	 * Types a cell of which can be changed in place; the rest show values put together
	 * from other entities or computed.
	 */
	public function isEditable(): bool
	{
		return !in_array(
			$this,
			[
				self::Users,
				self::Link,
				self::Tags,
				self::File,
				self::Image,
				self::Progress,
				self::Avatars,
				self::Buttons,
				self::TwoLines,
				self::Custom,
			],
			true,
		);
	}
}
