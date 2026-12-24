<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Embed;

enum CoworkConnectState: string
{
	case Frame = 'frame';
	case Connect = 'connect';
	case EndpointNotStandard = 'endpoint-not-standard';
	case NotHttps = 'not-https';
	case DemoLicence = 'demo-licence';
}
