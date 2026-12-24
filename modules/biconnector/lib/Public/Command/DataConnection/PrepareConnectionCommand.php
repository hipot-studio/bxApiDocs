<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Public\Command\DataConnection;

use Bitrix\BIConnector\Internal\Operation\DataConnection\CallerContext;
use Bitrix\BIConnector\Internal\Operation\DataConnection\DataConnectionAccess;
use Bitrix\BIConnector\Internal\Operation\DataConnection\DataConnectionArgumentContract;
use Bitrix\BIConnector\Internal\Operation\DataConnection\DataConnectionError;
use Bitrix\BIConnector\Internal\Operation\DataConnection\Manifest;
use Bitrix\BIConnector\Internal\Operation\DataConnection\NativeConnectionOperations;
use Bitrix\BIConnector\Internal\Operation\DataConnection\ResourceReference;
use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Context;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

Loc::loadMessages(__FILE__);

final class PrepareConnectionCommand extends AbstractCommand
{
	public function __construct(
		private readonly CallerContext $caller,
		private readonly array $input,
		private readonly DataConnectionAccess $access = new DataConnectionAccess(),
		private readonly ?NativeConnectionOperations $native = null,
	)
	{
	}

	protected function execute(): Result
	{
		$method = 'biconnector.connection.prepare';
		$valid = DataConnectionArgumentContract::validate($method, $this->input, $this->caller->channel);
		if (!$valid->isSuccess())
		{
			return $valid;
		}
		$readiness = $this->access->checkReadiness($this->caller);
		if (!$readiness->isSuccess())
		{
			return $readiness;
		}
		$input = DataConnectionArgumentContract::normalize($method, $this->input);
		if ($input['manifest']['tables'] === [])
		{
			return (new Result())->addError(new Error(
				'Connection preparation is unavailable.', DataConnectionError::ERROR_UNAVAILABLE,
			));
		}
		$native = $this->native ?? new NativeConnectionOperations(access: $this->access);
		$manifest = new Manifest($input['manifest']['tables'], $input['manifest']['acceptedTruncation']);
		$target = ResourceReference::fromArray($input['resourceRef']);
		$result = $target->kind === 'file'
			? $native->prepareFile($this->caller, $target, $manifest, $input['tableGroupIds'])
			: $native->prepareExternal($this->caller, $target, $manifest, $input['tableGroupIds']);
		if (!$result->isSuccess())
		{
			return $result;
		}
		$data = $result->getData();
		$response = array_intersect_key($data, array_flip([
			'manifestHash', 'manifest', 'tableGroupIds', 'resourceRef',
		]));
		$limit = $data['limitations']['rowLimit'];
		$messages = [];
		if ($limit > 0 && ($data['limitations']['sourceCount'] ?? 0) > $limit)
		{
			$messages[] = Loc::getMessage('BICONNECTOR_DATA_CONNECTION_PREPARE_ROW_LIMIT_EXCEEDED', [
				'#LIMIT#' => $this->formatNumber((int)$limit),
			]);
		}
		$response['limitations'] = ($limit > 0 ? ['rowLimit' => $limit] : []) + [
			'completenessKnown' => false,
			'acceptedTruncation' => $data['manifest']['acceptedTruncation'],
			'messages' => $messages,
		];

		return (new Result())->setData($response);
	}

	private function formatNumber(int $value): string
	{
		$culture = Context::getCurrent()?->getCulture();
		if ($culture === null)
		{
			return (string)$value;
		}

		return number_format(
			(float)$value,
			0,
			$culture->getNumberDecimalSeparator(),
			$culture->getNumberThousandsSeparator(),
		);
	}
}
