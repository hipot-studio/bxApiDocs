<?php

namespace Bitrix\Location\Routing;

enum TravelProfile: string
{
	case Car = 'car';
	case Foot = 'foot';
	case Bike = 'bike';
}
