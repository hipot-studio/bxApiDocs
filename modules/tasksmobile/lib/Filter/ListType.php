<?php

declare(strict_types=1);

namespace Bitrix\TasksMobile\Filter;

/**
 * The task-side lists the unified filter serves. The values are the wire ones: they arrive in the
 * list context the client sends, so tryFrom() is the whole validation the controller needs.
 */
enum ListType: string
{
	case Tasks = 'tasks';
	case Projects = 'projects';
	case Scrum = 'scrum';
	case Groups = 'groups';
	case UserGroups = 'user_groups';
}
