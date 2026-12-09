<?php

declare(strict_types=1);

namespace Bitrix\Ui\Public\Enum\Copilot;

enum CopilotAgentName: string
{
	case BITRIX_GPT = 'BitrixGPT Agent';
	case COPILOT = 'CoPilot Agent';
	case COWORK_CODE = 'Cowork/Code Agent';
}
