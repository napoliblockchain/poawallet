<?php

namespace app\models;

use Yii;
use yii\base\Model;
use Web3\Web3;
use yii\web\Controller;
use yii\validators\Validator;


/**
 * SendTokenForm is the model behind the send token form.
 */
class WizardWalletForm extends Model
{
    /** Public address only: the seed never leaves the browser in this form (SIP-045 step A). */
    public $address;


    /**
     * @return array the validation rules.
     */
    public function rules()
    {
        return [
            [['address'], 'required'],
            [['address'], 'match', 'pattern' => '/^0x[0-9a-fA-F]{40}$/D'],

        ];
    }

    /**
	 * @return array customized attribute labels
	 */
	public function attributeLabels()
	{
		return [
			'address'=>Yii::t('app','Address'),
		];
	}


}
