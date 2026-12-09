<?php

namespace app\components\logging;

/** Preserve diagnostic events without request dumps or live session credentials. */
final class PrivacyFileTarget extends \yii\log\FileTarget
{
    public $logVars = [];
    public $fileMode = 0600;
    public $dirMode = 0700;

    public function getMessagePrefix($message)
    {
        $app = \Yii::$app;
        $request = $app === null ? null : $app->getRequest();
        $ip = $request instanceof \yii\web\Request ? $request->getUserIP() : '-';
        $user = $app !== null && $app->has('user', true) ? $app->get('user') : null;
        $id = $user === null ? '-' : ($user->getIdentity(false)->id ?? '-');
        return "[$ip][$id]";
    }

    public function formatMessage($message)
    {
        if ($message[2] === 'yii\\symfonymailer\\Mailer::sendMessage') {
            $message[0] = 'Mail delivery failed.';
        }
        if (in_array($message[2], ['yii\\web\\User::renewAuthStatus', 'yii\\web\\User::getIdentityAndDurationFromCookie'], true)) {
            $message[0] = is_string($message[0])
                ? preg_replace('/: .*/s', ': [REDACTED]', $message[0])
                : 'Identity credential rejected.';
        }
        return parent::formatMessage($message);
    }
}
