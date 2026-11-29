<?php

namespace Bitrix\Sign\Type\B2e;

/**
 * Link of the Goskey replacement pass a journal record belongs to. There is no trace id in this
 * module, so the stage is what a chain of records is assembled by.
 */
enum GoskeyReplacementStage: string
{
	case Agent = 'agent';
	case Selection = 'selection';
	case Replacement = 'replacement';
	case Journal = 'journal';
}
