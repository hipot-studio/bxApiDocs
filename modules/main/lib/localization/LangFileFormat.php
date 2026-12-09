<?php

namespace Bitrix\Main\Localization;

/**
 * Storage format of a language file.
 */
enum LangFileFormat: string
{
	/** <name>.php with $MESS['CODE'] = 'text'; statements. */
	case Php = 'php';
	/** <name>.js with BX.Loc.setMessage({...}); the browser can load it as is. */
	case Js = 'js';
}
