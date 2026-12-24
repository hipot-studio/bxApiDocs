<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Controller;

use Bitrix\AiAssistant\Request\Dto\RequestSubjectDto;

interface SubjectAwareController
{
	public function setRequestSubject(?RequestSubjectDto $subject): void;
}
