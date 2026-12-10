<?php
namespace app\components;

use Yii;
use yii\base\Component;

use yii\web\HttpException;
use yii\helpers\Json;


use Web3\Web3;
use Web3\Contract;
use Web3\Providers\HttpProvider;
use kornrunner\Ethereum\Transaction;

use app\components\Settings;
// use app\components\WebApp;


class Erc20 extends Component
{
    public $user_id;

    public $balance = 0; // token balance
    public $decimals = 0; // decimals into smart contract
    // public $noncevalue = 0; // nonce count
    public $blocknumber = 0; // blocknumber
    public $transaction = null;


    public function __construct($user_id = 0) {
        $this->user_id = $user_id;
    }

    // public function __construct() {
    //     // $this->blockchain_id = $blockchain_id;
    // }

    private static function json ($data)
	{
		//Yii::$app->response->format = Response::FORMAT_JSON;
		return Json::encode($data);
	}

    private function setBalance($balance){
        $value = (string) $balance * 1;
        $this->balance = $value;
    }
    private function getBalance(){
        return $this->balance;
    }
    private function setDecimals($decimals){
        $this->decimals = $decimals;
    }
    private function getDecimals(){
        return $this->decimals;
    }
    private function setTransaction($transaction){
        $this->transaction = $transaction;
    }
    private function getTransaction(){
        return $this->transaction;
    }
    // recupera lo streaming json dal contenuto txt del body
    private function getJsonBody($response)
    {
        $start = strpos($response,'{',0);
        $substr = substr($response,$start);
        return json_decode($substr, true);
    }

    private function numberOfDecimals($value)
    {
        if ((int)$value == $value)
        {
            return 0;
        }
        else if (! is_numeric($value))
        {
            return false;
        }
        return strlen($value) - strrpos($value, '.') - 1;
    }


    /**
     * toAmountForContract
     * Trasforma string or integer in wei (importo per contract)
     *
     * @param string|int $value
     * @param int $decimals
     * @return string
     */
    private function toAmountForContract( $value, $contractDecimals)
    {
        $decimals = self::numberOfDecimals($value);
        $bc_integer = bcmul($value, bcpow(10, $decimals));
        $bc_pow = bcmul($bc_integer, bcpow(10, ($contractDecimals - $decimals) ) );
        // echo '<pre>'.print_r($bc_pow,true).'</pre>';
        // exit;
        return $bc_pow;
    }


    /**
     * Riferimento di una richiesta di pagamento Napay (QR con messaggio `napay:` + 32 esadecimali), accodato ai dati
     * di `transfer`: il contratto lo ignora, Napay lo legge dalla transazione per abbinare il pagamento.
     * @return string|null i 32 esadecimali, null se il messaggio non e un riferimento Napay
     */
    public static function napayReference($memo): ?string
    {
        return is_string($memo) && preg_match('/^napay:([0-9a-f]{32})$/D', $memo, $match) === 1 ? $match[1] : null;
    }

    private static function paymentReference($reference): string
    {
        if ($reference === null) return '';
        if (!is_string($reference) || preg_match('/^[0-9a-f]{32}$/D', $reference) !== 1) throw new \InvalidArgumentException('invalid_payment_reference');
        return $reference;
    }

    // sign and send a raw token transaction
    public function sendToken($item)
    {
        $tx = (object) $item;
        // echo '<pre>'.print_r($tx,true).'</pre>';
        $settings = Settings::poa($this->user_id);

        //$web3 = new Web3($settings->blockchain->url);
        $web3 = new Web3(new HttpProvider($settings->blockchain->url));

        // trasforma amount in valore wei
        $contractAmount = $this->toAmountForContract($tx->amount, $settings->smartContract->decimals);

        /**
          * This is fairly straightforward as per the ABI spec
          * First you need the function selector for test(address,uint256) which is the first four bytes of the keccak-256 hash of that string, namely 0xba14d606.
          * Then you need the address as a 32-byte word: 0x000000000000000000000000c5622be5861b7200cbace14e28b98c4ab77bd9b4.
          * Finally you need amount (10000) as a 32-byte word: 0x0000000000000000000000000000000000000000000000000000000000002710
            *	0x03746bfdeacebf4f37e099511c16683df3bac8eb																										 0000000000000000000000000000000000000000000000000000000000000079
        */
        $data_tx = [
            'selector' => '0xa9059cbb', //ERC20	0xa9059cbb function transfer(address,uint256)
            'address' => self::Encode("address", $tx->toAccount), // $receiving_address è l'indirizzo destinatario,
            'amount' => self::Encode("uint", $contractAmount), //$amount l'ammontare della transazione (da moltiplicare per 10^2)
        ];

        // gas: se supera 0x200b20 va in errore gas exceed limit
        $signed_transaction = self::signTransaction([
            'nonce' => $tx->nonce,
            'to' => $tx->contractAddress, //indirizzo contratto
            'gas' => $tx->gas,
            'gasPrice' => $tx->gasPrice,
            'value' => $tx->value,
            'data' => $data_tx['selector'] . $data_tx['address'] . $data_tx['amount'] . self::paymentReference($tx->reference ?? null),
        ], $tx->decryptedSign, (int) $tx->chainId); // la chiave derivata da json js AES to PHP

    	$response = null;
        $web3->eth->sendRawTransaction(sprintf('0x%s', $signed_transaction), function ($err, $tx) use (&$response){
            if ($err !== null) {
                $response = [
                    'success' => 0,
                    'message' => $err->getMessage(),
                    'tx' => null,
                ];
            }else{
                $response = [
                    'success' => 1,
                    'message' => '',
                    'tx' => $tx,
                ];
            }
        });
        return $response;
    }


    // get the transactions number of address
    public function getNonce($address, string $block = 'latest')
    {
        $settings = Settings::poa($this->user_id);
        // $web3 = new Web3($settings->blockchain->url);
        $web3 = new Web3(new HttpProvider($settings->blockchain->url));

    	$response = null;
		$web3->eth->getTransactionCount($address, $block, function ($err, $nonce) use (&$response) {
			if($err !== null) {
				throw new HttpException(501,$err->getMessage());
			}
            $response = gmp_intval($nonce->value);
		});

        return $response;

    }



    /*
	* This function retrieve the token balance of an address
	*/
	public function tokenBalance($fromAddress)
	{
        // echo '<pre>'.print_r($fromAddress,true).'</pre>';
        // echo '<pre>'.print_r($this->user_id,true).'</pre>';
        // exit;
        $settings = Settings::poa($this->user_id);
        // $web3 = new Web3($settings->blockchain->url);
        $web3 = new Web3(new HttpProvider($settings->blockchain->url));

        // echo '<pre>'.print_r($settings,true).'</pre>';
        // exit;

        $erc20abi = $settings->smartContract->contractType;
		$this->setDecimals($settings->smartContract->decimals);

        // echo '<pre>'.print_r($erc20abi,true).'</pre>';
        // exit;

		$utils = $web3->utils;
		$contract = new Contract($web3->provider, $erc20abi->smart_contract_abi);
		$contract->at($settings->smartContract->smart_contract_address)->call('balanceOf', $fromAddress, [
			'from' => $fromAddress
		], function ($err, $result) use ($contract, $utils) {


			if ($err !== null) {
				throw new HttpException(404,$err->getMessage());
			}
			// echo '<pre>'.print_r($result[0]->toString(),true).'</pre>';
			// exit;


			if (isset($result)) {
				//$balance = (string) $result[0]->value;
                // if (isset($result[0])){
                //
                //
                //     $value = $utils->toEther((string)$result[0]->value, 'ether');
                // } else {
                //     $value = $utils->toEther((string)$result['balance']->value, 'ether');
                // }
				// $Value0 = (string) $value[0]->value;
                // $Value1 = (string) $value[1]->value;
                // $Value2 = ($Value0 + $Value1) / pow(10, $this->getDecimals());
                $Value2 = $result[0]->toString();

				$this->setBalance($Value2);
			}
            // echo '<pre>'.print_r($result,true).'</pre>';
            // echo '<pre>'.print_r($value,true).'</pre>';
            // echo '<pre>'.print_r($Value0,true).'</pre>';
            // echo '<pre>'.print_r($Value1,true).'</pre>';
            // echo '<pre>'.print_r($this->getBalance(),true).'</pre>';
			// exit;
		});

		return $this->getBalance();

	}

    public function gasBalance($address)
    {
        $settings = Settings::poa();
        $web3 = new Web3(new HttpProvider($settings->blockchain->url));

        //recupero il balance
        $balance = 0;
        $web3->eth->getBalance($address, function ($err, $response) use (&$balance){
            // $jsonBody = $this->getJsonBody($err);

            if ($err !== NULL){
                throw new HttpException(504,$err->getMessage());
            }
            $balance = $response->toString() ;
        });
        $value = (string) $balance * 1;
		$balance = $value / (1*pow(10,18)); //1000000000000000000;

        return $balance;

    }


    public function getBlockInfo($blocknumber = 'latest', $search = false, $url = null)
    {
        // echo '<pre>Response from getBlockInfo is: '.print_r($this->user_id,true).'</pre>';

        if (null === $url){
            $settings = Settings::poa($this->user_id);
            $url = $settings->blockchain->url;
        }
        // echo 'settings id: <pre>'.print_r($settings->id,true).'</pre>';
        // echo 'blockchain url: <pre>'.print_r($settings->blockchain->url,true).'</pre>';
        //
        // echo 'blockchain url: <pre>'.print_r($url,true).'</pre>';
        // exit;

        // $web3 = new Web3($url);
        $web3 = new Web3(new HttpProvider($url));


        // echo 'set web3!';


		$response = null;
		$web3->eth->getBlockByNumber($blocknumber,$search, function ($err, $block) use (&$response){
			if ($err !== null) {
                // echo 'response from get is: <pre>'.print_r($err,true).'</pre>';exit;

				return $this->json(['error'=>$err]);
			}
            // echo 'response from get is: <pre>'.print_r($block,true).'</pre>';exit;

			$response = $block;
		});
        // echo 'block info: <pre>'.print_r($response,true).'</pre>';
        // return;
        // exit;
        return $response;
    }

    public function getReceipt($hash)
    {
        $settings = Settings::poa($this->user_id);
        // $web3 = new Web3($settings->blockchain->url);
        $web3 = new Web3(new HttpProvider($settings->blockchain->url));

		$contract = new Contract($web3->provider, $settings->smartContract->contractType->smart_contract_abi);

		$response = null;
        $contract->eth->getTransactionReceipt($hash, function ($err, $receipt) use (&$response){
            if ($err !== null) {
          		return $this->json($err);
            }
            $response = $receipt;
        });
        return $response;
    }

    public function getBlockByHash($hash)
    {
        $settings = Settings::poa($this->user_id);
        // $web3 = new Web3($settings->blockchain->url);
        $web3 = new Web3(new HttpProvider($settings->blockchain->url));

		$response = null;
        $web3->eth->getBlockByHash($hash, true, function ($err, $block) use (&$response){
            if ($err !== null) {
          		return $this->json($err);
            }
            $response = $block;
        });
        return $response;
    }



    public function getGasLimit($toAddress,$fromAddress,$amount)
    {
        $settings = Settings::poa($this->user_id);
        // $web3 = new Web3($settings->blockchain->url);
        $web3 = new Web3(new HttpProvider($settings->blockchain->url));
        $erc20abi = $settings->smartContract->contractType;

        // // trasforma un numero decimale in valore wei
        $contractAmount = $this->toAmountForContract($amount, $settings->smartContract->decimals);

		$gasLimit = 0;
		$contract = new Contract($web3->provider, $erc20abi->smart_contract_abi);
		$contract->at($settings->smartContract->smart_contract_address)->estimateGas(
            'transfer',
            $toAddress,
            $contractAmount,
            [
                'from'=>$fromAddress,
            ]
            , function ($err, $result) use (&$gasLimit) {
                // echo '<pre>' . print_r($result, true) . '</pre>';
                // echo '<pre>' . print_r($err, true) . '</pre>';
		        // exit;
                // if ($err !== null) {
                //     throw new HttpException(404,$err->getMessage());
                // }
                if (isset($result)) {
                    $gasLimit = gmp_strval($result->value);
                }
		});

        return $gasLimit;


    }


    /** Topic dell'evento ERC-20 Transfer(address,address,uint256). */
    public const TRANSFER_TOPIC = '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';

    /**
     * Valore uint256 esadecimale (campo data di un log Transfer, es. 0x...04d2) in token con $decimals decimali.
     * Conversione esatta (GMP), nessun float intermedio sugli interi grandi.
     */
    public static function wei2eth($wei, $decimals): float
    {
        if (!is_string($wei) || preg_match('/^0x[0-9a-fA-F]{1,64}$/D', $wei) !== 1 || !is_int($decimals) || $decimals < 0 || $decimals > 18) {
            throw new \InvalidArgumentException('invalid_token_amount');
        }
        $units = gmp_strval(gmp_init(substr($wei, 2), 16));
        if ($decimals === 0) return (float) $units;
        $units = str_pad($units, $decimals + 1, '0', STR_PAD_LEFT);
        return (float) (substr($units, 0, -$decimals) . '.' . substr($units, -$decimals));
    }

    /** Importo del Transfer del token nella ricevuta (log del contratto indicato con topic Transfer), null se assente. */
    public static function transferAmount(object $receipt, string $tokenAddress, int $decimals): ?float
    {
        foreach ((array) ($receipt->logs ?? []) as $log) {
            if (!is_object($log) || strcasecmp((string) ($log->address ?? ''), $tokenAddress) !== 0) continue;
            $topics = (array) ($log->topics ?? []);
            if (strtolower((string) ($topics[0] ?? '')) !== self::TRANSFER_TOPIC) continue;
            return self::wei2eth((string) ($log->data ?? ''), $decimals);
        }
        return null;
    }

    /* funzione per codificare il valore $value del tipo $type in hex */
	private function Encode(string $type, $value): string {
		 $len = preg_replace('/[^0-9]/', '', $type);

		 if (!$len) {
			 $len = null;
		 }

		 $type = preg_replace('/[^a-z]/', '', $type);
		 switch ($type) {
			 case "hash":
			 case "address":
				 if (substr($value, 0, 2) === "0x") {
					 $value = substr($value, 2);
				 }
				 break;
			 case "uint":
			 case "int":
				 //$value = BcMath::DecHex($value);
				 $value = dechex($value);
				 break;
			 case "bool":
				 $value = $value === true ? 1 : 0;
				 break;
			 case "string":
				 $value = self::Str2Hex($value);
				 break;
			 default:
				 echo 'Cannot encode value of type '. $type;
				 break;
		 }
		 return substr(str_pad(strval($value), 64, "0", STR_PAD_LEFT), 0, 64);
	}

    public function loadGas($address)
    {
        $settings = Settings::poa();
        
        $web3 = new Web3(new HttpProvider($settings->blockchain->url));
        $response = null;
        
        // echo '<pre>'.print_r(self::gasBalance($address),true).'</pre>';
        // echo '<pre>'.print_r($settings,true).'</pre>';exit;

        $balance = self::gasBalance($address);
        $limit = 0.1;

        // if ($balance <= $limit){
        //     echo "balance: ".WebApp::si_formatter($balance)." è minore di ".$limit;
        // } else {
        //     echo "balance: ".WebApp::si_formatter($balance)." è MAGGIORE di ".$limit;
        // }
        // exit;
        //
        if ($balance <= $limit) {
            if ($settings->blockchain->zerogas == 1){

            // HO LASCIATO SOLO IL SEALER DI FIDELITY!
            //if ($settings->blockchain->id == 2){
                $sealer_account = Yii::$app->params['sealer_account_3'];
                $prv_key = Yii::$app->params['sealer_prvkey_3'];
            //} else if ($settings->blockchain->id == 3) {
            //    $sealer_account = Yii::$app->params['sealer_account_3'];
            //    $prv_key = Yii::$app->params['sealer_prvkey_3'];
            } else {
                return $balance;
            }

            // faucet disabled when the sealer is not configured in the environment
            if (empty($sealer_account) || empty($prv_key)) {
                return $balance;
            }

            // preparing items
            $fromAccount = $sealer_account; // sealer
            // $amount = 1;
            $toAccount = $address;
            // $hex = dechex(21000);
            // $gas = '0x'.$hex;

            // recupero la nonce per l'account
            $nonce = $this->getNonce($fromAccount);

            // echo '<pre>' . print_r($nonce, true) . '</pre>';exit;
            // echo '<pre>' . print_r($fromAccount, true) . '</pre>';
            // echo '<pre>'.print_r('0x' . dechex($nonce),true).'</pre>';exit;

            $signed_transaction = self::signTransaction([
                'nonce' => $nonce,
                'to' => $toAccount, //indirizzo commerciante
                'gas' => '0x200b20', // gas necessario per la transazione
                'gasPrice' => '1000', // wei
                'value' => '0xDE0B6B3A7640000', // 1 ETH = 10^18 wei
                'data' => '', // nessun dato per contratto
            ], $prv_key, (int) $settings->blockchain->chain_id);

            // echo '<pre>' . print_r($transaction, true) . '</pre>';exit;


            $web3->eth->sendRawTransaction(sprintf('0x%s', $signed_transaction), function ($err, $tx) use (&$response){
                if ($err !== null) {
                    // $jsonBody = $this->getJsonBody($err->getMessage());

                    // if ($jsonBody === NULL){
                        throw new HttpException(502,'ERROR: '. $err->getMessage());
                    // }else{
                    //     throw new HttpException(503,$jsonBody['error']['message']);
                    // }
                }
                $response = $tx;
            });
        }

        return self::gasBalance($address);

    }

    /** metà dell'ordine di secp256k1: firme con s più alto non sono accettate dalla rete (EIP-2) */
    private const SECP256K1_HALF_N = '7fffffffffffffffffffffffffffffff5d576e7357a4501ddfe92f46681b20a0';

    /**
     * Importo decimale in unità del token (al massimo $decimals cifre decimali), come intero in stringa decimale.
     * @return string|null null se l'importo non è un numero valido
     */
    public static function amountUnits($amount, int $decimals): ?string
    {
        if (!is_string($amount) || $decimals < 0 || $decimals > 36) return null;
        $pattern = $decimals === 0 ? '/^(\d{1,30})$/D' : '/^(\d{1,30})(?:\.(\d{1,' . $decimals . '}))?$/D';
        if (preg_match($pattern, trim($amount), $match) !== 1) return null;
        $units = ltrim($match[1] . str_pad($match[2] ?? '', $decimals, '0'), '0');
        return $units === '' ? '0' : $units;
    }

    /**
     * Dati di transfer(to, units) del token con l'eventuale riferimento napay in coda: SIP-045, preparati dal server e
     * controllati dal browser prima della firma.
     */
    public static function transferData(string $to, string $units, ?string $reference): string
    {
        if (preg_match('/^0x[0-9a-fA-F]{40}$/D', $to) !== 1 || preg_match('/^[0-9]{1,78}$/D', $units) !== 1) {
            throw new \InvalidArgumentException('invalid_transfer');
        }
        return '0xa9059cbb' . str_pad(strtolower(substr($to, 2)), 64, '0', STR_PAD_LEFT)
            . str_pad(gmp_strval(gmp_init($units, 10), 16), 64, '0', STR_PAD_LEFT) . self::paymentReference($reference);
    }

    /** selettore di certify(bytes32) del registro BlockCert (SIP-047) */
    public const CERTIFY_SELECTOR = '0x24c74c78';

    /** Dati di certify(hash) del registro BlockCert: SIP-047, controllati dal server e dal browser prima della firma. */
    public static function certifyData(string $documentHash): string
    {
        if (preg_match('/^[0-9a-fA-F]{64}$/D', $documentHash) !== 1) {
            throw new \InvalidArgumentException('invalid_document_hash');
        }
        return self::CERTIFY_SELECTOR . strtolower($documentHash);
    }

    /**
     * Gas stimato dal nodo per una chiamata del mittente; null se il nodo la rifiuta (per esempio un revert del
     * contratto: documento già certificato, registro in pausa).
     */
    public function estimateGas(string $from, string $to, string $data): ?string
    {
        $settings = Settings::poa($this->user_id);
        $web3 = new Web3(new HttpProvider($settings->blockchain->url));
        $gas = null;
        $web3->eth->estimateGas(['from' => $from, 'to' => $to, 'value' => '0x0', 'data' => $data], function ($err, $result) use (&$gas) {
            if ($err === null && $result instanceof \phpseclib\Math\BigInteger) {
                $gas = $result->toString();
            } elseif ($err === null && is_object($result) && isset($result->value)) {
                $gas = gmp_strval($result->value);
            }
        });
        return $gas !== null && preg_match('/^[1-9][0-9]{0,9}$/D', $gas) === 1 ? $gas : null;
    }

    /** hash EIP-155 da firmare per una transazione legacy (campi come in signTransaction), esadecimale senza 0x */
    public static function signingHash(array $tx, int $chainId): string
    {
        return self::legacyTransaction($tx)->hash($chainId);
    }

    /**
     * Transazione firmata nel browser: i campi sono quelli preparati qui, dal browser arriva solo la firma (r, s e
     * v = 27 o 28). Nessun RLP ricevuto da fuori: la transazione si ricompone sul server.
     * @return string transazione firmata in esadecimale senza 0x
     */
    public static function serializeSigned(array $tx, int $chainId, int $v, string $r, string $s): string
    {
        if ($chainId <= 0 || !in_array($v, [27, 28], true) || !self::validSignaturePart($r) || !self::validSignaturePart($s, true)) {
            throw new \InvalidArgumentException('invalid_signature');
        }
        $input = self::legacyTransaction($tx)->getInput();
        $input['v'] = dechex($v - 27 + 35 + $chainId * 2);
        $input['r'] = ltrim(strtolower(substr($r, 2)), '0');
        $input['s'] = ltrim(strtolower(substr($s, 2)), '0');
        $items = [];
        foreach ($input as $value) {
            $items[] = $value === '' ? '' : '0x' . (strlen($value) % 2 === 0 ? $value : '0' . $value);
        }
        return (new \kornrunner\RLP\RLP())->encode($items);
    }

    /** r o s di una firma: 32 byte esadecimali con 0x, diversi da zero; s anche nella metà bassa (EIP-2) */
    public static function validSignaturePart($value, bool $isS = false): bool
    {
        if (!is_string($value) || preg_match('/^0x[0-9a-fA-F]{64}$/D', $value) !== 1) return false;
        $number = gmp_init(substr($value, 2), 16);
        return gmp_sign($number) > 0 && (!$isS || gmp_cmp($number, gmp_init(self::SECP256K1_HALF_N, 16)) <= 0);
    }

    /**
     * Mittente di una firma, dal precompilato ecrecover della chain (eth_call all'indirizzo 0x01).
     * @return string|null indirizzo in minuscolo con 0x, null se la firma non è valida
     */
    public function recoverSigner(string $hash, int $v, string $r, string $s): ?string
    {
        if (preg_match('/^[0-9a-fA-F]{64}$/D', $hash) !== 1 || !in_array($v, [27, 28], true)
            || !self::validSignaturePart($r) || !self::validSignaturePart($s, true)) {
            return null;
        }
        $settings = Settings::poa($this->user_id);
        $web3 = new Web3(new HttpProvider($settings->blockchain->url));
        $input = '0x' . strtolower($hash) . str_pad(dechex($v), 64, '0', STR_PAD_LEFT) . strtolower(substr($r, 2) . substr($s, 2));
        $signer = null;
        $web3->eth->call(['to' => '0x0000000000000000000000000000000000000001', 'data' => $input], 'latest', function ($err, $result) use (&$signer) {
            if ($err === null && is_string($result) && preg_match('/^0x0{24}([0-9a-fA-F]{40})$/D', $result, $match) === 1
                && $match[1] !== str_repeat('0', 40)) {
                $signer = '0x' . strtolower($match[1]);
            }
        });
        return $signer;
    }

    /**
     * Invia una transazione già firmata.
     * @return array success (1/0), message, tx (hash)
     */
    public function sendRaw(string $signed): array
    {
        $settings = Settings::poa($this->user_id);
        $web3 = new Web3(new HttpProvider($settings->blockchain->url));
        $response = ['success' => 0, 'message' => 'no_response', 'tx' => null];
        $web3->eth->sendRawTransaction('0x' . preg_replace('/^0x/i', '', $signed), function ($err, $tx) use (&$response) {
            $response = $err !== null
                ? ['success' => 0, 'message' => $err->getMessage(), 'tx' => null]
                : ['success' => 1, 'message' => '', 'tx' => $tx];
        });
        return $response;
    }

    private static function legacyTransaction(array $tx): Transaction
    {
        return new Transaction(
            self::minimalHex($tx['nonce']),
            self::minimalHex($tx['gasPrice']),
            self::minimalHex($tx['gas']),
            preg_replace('/^0x/i', '', (string) $tx['to']),
            self::minimalHex($tx['value']),
            preg_replace('/^0x/i', '', (string) $tx['data'])
        );
    }

    /**
     * firma una transazione legacy EIP-155 (kornrunner/ethereum-offline-raw-tx)
     * Valori interi: int, stringa decimale o esadecimale con 0x; gasPrice in wei.
     * @return string transazione firmata in esadecimale senza 0x
     */
    private static function signTransaction(array $tx, string $privateKey, int $chainId): string
    {
        return self::legacyTransaction($tx)->getRaw(preg_replace('/^0x/i', '', trim($privateKey)), $chainId);
    }

    /**
     * intero (int, decimale o 0x-esadecimale) in esadecimale minimo senza 0x; zero = stringa vuota
     */
    private static function minimalHex($value): string
    {
        $value = trim((string) $value);
        $number = preg_match('/^0x/i', $value) ? gmp_init(substr($value, 2) === '' ? '0' : substr($value, 2), 16) : gmp_init($value === '' ? '0' : $value, 10);
        if (gmp_sign($number) < 0) {
            throw new \InvalidArgumentException('Negative transaction value');
        }
        return gmp_cmp($number, 0) === 0 ? '' : gmp_strval($number, 16);
    }
}
