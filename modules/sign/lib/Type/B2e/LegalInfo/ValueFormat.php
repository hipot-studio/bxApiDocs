<?php

namespace Bitrix\Sign\Type\B2e\LegalInfo;

enum ValueFormat: string
{
	case STRING = 'string';
	case SNILS = 'snils';
	case INN = 'inn';
	case DATE = 'date';
	case ADDRESS = 'address';
	case URL = 'url';
	case ENUMERATION = 'enumeration';
	case FULL_NAME = 'fullname';
}
