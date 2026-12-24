<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Public\Command\DataConnection;

use Bitrix\BIConnector\Internal\Operation\DataConnection\CallerContext;
use Bitrix\BIConnector\Internal\Operation\DataConnection\DataConnectionArgumentContract;
use Bitrix\BIConnector\Internal\Operation\DataConnection\Manifest;
use Bitrix\BIConnector\Internal\Operation\DataConnection\NativeConnectionOperations;
use Bitrix\BIConnector\Internal\Operation\DataConnection\ResourceReference;
use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Result;

final class ApplyConnectionTablesCommand extends AbstractCommand
{
	/**
	 * @param array $input {resourceRef, manifest, manifestHash, tableGroupIds} of an external source or a Disk file.
	 */
	public function __construct(
		private readonly CallerContext $caller,
		private readonly array $input,
		private readonly NativeConnectionOperations $native = new NativeConnectionOperations(),
	)
	{
	}

	protected function execute(): Result
	{
		$method = 'biconnector.connectiontable.add';
		$valid = DataConnectionArgumentContract::validate($method, $this->input, $this->caller->channel);
		if (!$valid->isSuccess())
		{
			return $valid;
		}
		$input = DataConnectionArgumentContract::normalize($method, $this->input);
		$target = ResourceReference::fromArray($input['resourceRef']);
		$manifest = new Manifest($input['manifest']['tables'], $input['manifest']['acceptedTruncation']);
		$applied = $target->kind === 'file'
			? $this->native->applyFile($this->caller, $target, $manifest, $input['manifestHash'],
				$input['tableGroupIds'])
			: $this->native->applyExternal($this->caller, $target, $manifest, $input['manifestHash'],
				$input['tableGroupIds']);
		if (!$applied->isSuccess())
		{
			return $applied;
		}
		$data = $applied->getData();
		$limit = $data['limitations']['rowLimit'];

		return (new Result())->setData([
			'datasetIds' => $data['datasetIds'], 'resourceRef' => $data['resourceRef'],
			'limitations' => ['completenessKnown' => false, 'acceptedTruncation' => $data['acceptedTruncation'],
				'messages' => []] + ($limit > 0 ? ['rowLimit' => $limit] : []),
			'correlationId' => $data['correlationId'],
		]);
	}
}
