<?php

namespace Bitrix\UI\DataGrid;

/**
 * The place of a stage in its pipeline: the client draws finished stages apart from the working ones.
 */
enum StageSemantics: string
{
	case Process = 'process';
	case Success = 'success';
	case Failure = 'failure';
}
