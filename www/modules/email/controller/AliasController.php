<?php


namespace GO\Email\Controller;


class AliasController extends \GO\Base\Controller\AbstractModelController {

	protected $model = 'GO\Email\Model\Alias';

	/**
	 * When aliases are disabled, only users with the "Change accounts" right may add them
	 */
	protected function beforeSubmit(&$response, &$model, &$params) {
		if($model->isNew() && !\GO\Email\Model\Account::mayChangeAddresses()) {
			throw new \GO\Base\Exception\AccessDenied();
		}

		return parent::beforeSubmit($response, $model, $params);
	}

	/**
	 * When aliases are disabled, only users with the "Change accounts" right may delete them
	 */
	protected function beforeDelete(&$response, &$model, &$params) {
		if(!\GO\Email\Model\Account::mayChangeAddresses()) {
			throw new \GO\Base\Exception\AccessDenied();
		}

		return parent::beforeDelete($response, $model, $params);
	}

	protected function beforeStore(&$response, &$params, &$store) {

		$store->setDefaultSortOrder('name');

		return parent::beforeStore($response, $params, $store);
	}

	protected function getStoreParams($params) {
		
		if(empty($params['account_id'])){
			$findParams = \GO\Base\Db\FindParams::newInstance()
							->select('t.*')
							->joinModel(array(
									'model' => 'GO\Email\Model\AccountSort',
									'foreignField' => 'account_id', //defaults to primary key of the remote model
									'localField' => 'account_id', //defaults to primary key of the model
									'type' => 'LEFT',
									'tableAlias'=>'sor',
									"criteria"=>  \GO\Base\Db\FindCriteria::newInstance()->addCondition('user_id', \GO::user()->id,"=",'sor')
							))
							->ignoreAdminGroup()
							->permissionLevel(\GO\Base\Model\Acl::CREATE_PERMISSION)
							->order(array('order','default'), array('DESC','DESC'));
		}else
		{
			$findParams = \GO\Base\Db\FindParams::newInstance();
			$findParams->getCriteria()->addCondition("account_id", $params['account_id'])->addCondition("default", 1,'!=');
		}

		return $findParams;
	}

	public function formatStoreRecord($record, $model, $store) {
		
		$r = new \GO\Base\Mail\EmailRecipients();
		$r->addRecipient($model->email, $model->name);
		$record['from'] = (string) $r;
		$record['html_signature'] = \GO\Base\Util\StringHelper::text_to_html($model->signature);
		$record['plain_signature'] = $model->signature;
		$record['signature_below_reply'] = $model->account->signature_below_reply;
		$record['template_id']=0;
		
		unset($record['signature']);
		
		$record['template_id'] = $model->account->getDefaultTemplateId(true);


		return parent::formatStoreRecord($record, $model, $store);
	}

}
