<?php

namespace app\components;

use app\models\MPWallets;
use app\models\Notifications;
use app\models\NotificationsReaders;
use app\models\PushSubscriptions;
use app\models\Transactions;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Yii;
use yii\helpers\Json;
use yii\helpers\Url;

/**
 * Notifiche utente su tre canali:
 * - database (mp_notifications + mp_notifications_readers): elenco e badge in app
 * - web push (VAPID): notifica sul dispositivo anche ad app chiusa
 * - realtime (Redis -> ws-notify): aggiorna subito le pagine aperte
 *
 * Ogni canale e indipendente: un errore su push o realtime non blocca gli altri.
 */
class NotificationService
{
    private const LOG_CATEGORY = 'notification';

    /**
     * Salva la notifica e la invia su push e realtime.
     *
     * @param array $attributes id_user, type, status, description, url, timestamp, price
     * @param string $app tipo di iscrizione push (mp_subscriptions.type)
     * @return array payload push (vuoto se la push non e stata inviata)
     */
    public static function notify(array $attributes, string $app = 'wallet'): array
    {
        $userId = (int) $attributes['id_user'];
        unset($attributes['id_user']);

        $notification = new Notifications();
        $notification->attributes = $attributes;
        if (!$notification->insert()) {
            Yii::warning('Notification not saved: ' . Json::encode($notification->getErrors()), self::LOG_CATEGORY);
            return [];
        }

        $reader = new NotificationsReaders();
        $reader->id_user = $userId;
        $reader->id_notification = $notification->id;
        $reader->alreadyread = NotificationsReaders::STATUS_UNREAD;
        if (!$reader->insert()) {
            Yii::warning("Notification reader not saved for user {$userId}: " . Json::encode($reader->getErrors()), self::LOG_CATEGORY);
            return [];
        }

        $payload = self::buildPushPayload($notification, $app);

        $sent = 0;
        try {
            $sent = self::sendPush($userId, $payload, $app);
        } catch (\Throwable $e) {
            Yii::warning("Push failed for user {$userId}: {$e->getMessage()}", self::LOG_CATEGORY);
        }

        self::publishRealtime($userId, $notification);

        return $sent > 0 ? $payload : [];
    }

    /**
     * Notifiche di un trasferimento completato: una al mittente e una al destinatario, se hanno un wallet qui.
     * Va chiamata solo da chi ha portato davvero la transazione a "complete" (aggiornamento atomico riuscito),
     * così ogni trasferimento ha una sola coppia di notifiche; l'indicizzatore wallet-realtime usa gli stessi testi.
     * Testi salvati in inglese (lingua sorgente), tradotti alla lettura.
     *
     * @return array payload push del mittente (vuoto se non inviato)
     */
    public static function transferCompleted(Transactions $transaction, string $symbol): array
    {
        $params = ['amount' => $transaction->token_price, 'symbol' => $symbol];
        $base = [
            'type' => 'token',
            'status' => 'complete',
            'url' => Url::to(['/transactions/view', 'id' => WebApp::encrypt($transaction->id)]),
            'timestamp' => time(),
            'price' => $transaction->token_price,
        ];
        $payload = [];
        $sender = MPWallets::find()->userIdFromAddress($transaction->from_address);
        if ($sender !== null) {
            $payload = self::notify($base + ['id_user' => $sender,
                'description' => Yii::t('app', 'A transaction you sent of {amount} {symbol} has been completed.', $params, 'en-US')]);
        }
        $receiver = MPWallets::find()->userIdFromAddress($transaction->to_address);
        if ($receiver !== null) {
            self::notify($base + ['id_user' => $receiver,
                'description' => Yii::t('app', 'You received a new transaction of {amount} {symbol}.', $params, 'en-US')]);
        }
        return $payload;
    }

    /**
     * Invia il payload a tutte le iscrizioni push dell'utente; rimuove quelle scadute.
     *
     * @return int numero di invii riusciti
     */
    public static function sendPush(int $userId, array $payload, string $app = 'wallet'): int
    {
        $vapid = Settings::vapid();
        if ($vapid === null) {
            return 0;
        }

        $subscriptions = PushSubscriptions::find()
            ->where(['id_user' => $userId, 'type' => $app])
            ->all();
        if ($subscriptions === []) {
            return 0;
        }

        $webPush = new WebPush([
            'VAPID' => [
                'subject' => $vapid->subject,
                'publicKey' => $vapid->public_key,
                'privateKey' => $vapid->private_key,
            ],
        ], [
            'TTL' => 64800,
        ]);

        $json = Json::encode($payload);
        foreach ($subscriptions as $subscription) {
            $webPush->queueNotification(Subscription::create([
                'endpoint' => $subscription->endpoint,
                'keys' => [
                    'p256dh' => $subscription->p256dh,
                    'auth' => $subscription->auth,
                ],
            ]), $json);
        }

        $sent = 0;
        foreach ($webPush->flush() as $report) {
            if ($report->isSuccess()) {
                $sent++;
                continue;
            }
            if ($report->isSubscriptionExpired()) {
                PushSubscriptions::deleteAll(['id_user' => $userId, 'endpoint' => $report->getEndpoint()]);
                continue;
            }
            Yii::warning("Push not delivered for user {$userId}: {$report->getReason()}", self::LOG_CATEGORY);
        }

        return $sent;
    }

    /**
     * Avvisa ws-notify (canale Redis) che l'utente ha una nuova notifica.
     * Senza componente redis configurato non fa nulla.
     */
    public static function publishRealtime(int $userId, Notifications $notification): void
    {
        if (!Yii::$app->has('redis')) {
            return;
        }

        try {
            Yii::$app->redis->publish(Yii::$app->params['notify.channel'], Json::encode([
                'user_id' => $userId,
                'notification' => [
                    'id' => $notification->id,
                    'title' => self::title($notification->type),
                    'type' => $notification->type,
                    'created_at' => (int) $notification->timestamp,
                ],
            ]));
        } catch (\Throwable $e) {
            Yii::warning("Realtime publish failed for user {$userId}: {$e->getMessage()}", self::LOG_CATEGORY);
        }
    }

    /**
     * Payload letto da web/service-worker.js (evento push).
     */
    private static function buildPushPayload(Notifications $notification, string $app): array
    {
        return [
            'title' => '[' . self::title($notification->type) . '] - ' . Yii::t('app', 'New message'),
            'body' => $notification->description,
            'icon' => '/brand/icon-192.png',
            'badge' => '/brand/icon-192.png',
            'image' => '/brand/icon-512.png',
            'sound' => 'src/sounds/notify.mp3',
            'vibrate' => [200, 100, 200, 100, 200],
            'tag' => 'notify',
            'renotify' => true,
            // il service worker legge openUrl al primo livello
            'openUrl' => $notification->url,
            'data' => [
                'priority' => 'high',
                'openUrl' => $notification->url,
                'app' => $app,
            ],
            'actions' => [
                ['action' => 'openUrl', 'title' => Yii::t('app', 'Yes'), 'icon' => '/css/images/chk_on.png'],
                ['action' => 'close', 'title' => Yii::t('app', 'No'), 'icon' => '/css/images/chk_off.png'],
            ],
        ];
    }

    private static function title(?string $type): string
    {
        return in_array($type, ['token', 'contact'], true) ? 'Napay Wallet' : 'Wallet';
    }
}
