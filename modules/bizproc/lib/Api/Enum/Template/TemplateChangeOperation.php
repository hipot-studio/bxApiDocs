<?php

namespace Bitrix\Bizproc\Api\Enum\Template;

enum TemplateChangeOperation: string
{
	case Renamed = 'renamed';
	case Resized = 'resized';
	case MovedResized = 'movedResized';
	case Collapsed = 'collapsed';
	case Expanded = 'expanded';
	case KeyRenamed = 'keyRenamed';
	case KeyRemoved = 'keyRemoved';
	case AudienceSet = 'audienceSet';
	case AudienceChanged = 'audienceChanged';
	case StoppedToDraft = 'stoppedToDraft';
	case DraftsDeleted = 'draftsDeleted';
	case PilotFinished = 'pilotFinished';
}
