<?php

declare(strict_types=1);

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

/**
 * A note on the canvas of the process editor. It takes no part in the run: the text and the colour live in the node
 * part of the template, not in the properties.
 */
class CBPCommentNode extends CBPActivity
{
	public function __construct($name)
	{
		parent::__construct($name);

		$this->arProperties = [
			'Title' => '',
		];
	}

	public function execute(): int
	{
		return CBPActivityExecutionStatus::Closed;
	}
}
