<?php
class CStat extends CTraffic {}
class CVisit extends CPage {}
class CStatCountry extends CCountry {}
class CAllStatistic extends CStatistics {}
class CStatistic extends CStatistics
{
	public function Stoplist($test = 'N')
	{
		return CStopList::Check($test);
	}

	public function KeepStatistic($HANDLE_CALL=false)
	{
		CStatistics::Keep($HANDLE_CALL);
	}
}
