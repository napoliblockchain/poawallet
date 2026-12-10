#!/bin/sh
# Offline privacy regressions only: no ports, DB service, production config or shared runtime.
set -eu
root=$(CDPATH= cd -- "$(dirname -- "$0")/../.." && pwd -P)
image=${WALLET_TEST_IMAGE:-napay/poawallet:dev}
node_image=${WALLET_NODE_TEST_IMAGE:-napay/chain-tools:backup-drill}
docker image inspect "$image" "$node_image" >/dev/null
php_test() {
    docker run --rm --pull=never --network none --read-only --cap-drop ALL --security-opt no-new-privileges \
        --user 33:33 --memory 256m --cpus 1 --pids-limit 64 --tmpfs /tmp:rw,noexec,nosuid,nodev,size=32m \
        -v "$root/config:/var/www/config:ro" -v "$root/components:/var/www/components:ro" \
        -v "$root/controllers:/var/www/controllers:ro" -v "$root/models:/var/www/models:ro" \
        -v "$root/views:/var/www/views:ro" -v "$root/tests:/var/www/tests:ro" -v "$root/web:/var/www/web:ro" \
        -v "$root/assets:/var/www/assets:ro" -v "$root/messages:/var/www/messages:ro" \
        --entrypoint php "$image" "/var/www/tests/security/$1.php" "${2:-prod}"
}
for test in logging-privacy error-handler wallet-secrets wallet-forms ownership access-control notifications sip045-signing blockcert; do
    php_test "$test"
done
php_test logging-privacy dev
docker run --rm --pull=never --network none --read-only --cap-drop ALL --security-opt no-new-privileges \
    --user 1000:1000 --memory 256m --cpus 1 --pids-limit 64 --tmpfs /tmp:rw,noexec,nosuid,nodev,size=32m \
    -e NAPAY_TEST_APP_ROOT=/app -v "$root:/app:ro" --entrypoint sh "$node_image" -c '
        set -eu
        node /app/tests/security/browser-privacy.cjs
        node /app/tests/security/seed-cipher.cjs
        node /app/tests/security/sip045-library.cjs
        node /app/tests/security/wallet-keys.cjs
        node /app/tests/security/send-dialog.cjs
        node /app/tests/security/attestation-pdf.cjs
        node --check /app/web/bundles/certify/certify.js
        node /app/tests/offline-brand.cjs /app
        node --check /app/web/service-worker.js
        node --check /app/web/src/js/idb-utility.js
        node --check /app/web/bundles/walletkeys/wallet-keys.js
        node --check /app/web/js/pincode/pincode-utility.js
        node --check /app/web/js/pincode/pincode-settings.js
        node --check /app/web/js/global.script.js
    '
docker run --rm --pull=never --network none --read-only --cap-drop ALL --security-opt no-new-privileges \
    --user 33:33 --memory 256m --cpus 1 --pids-limit 64 --tmpfs /tmp:rw,noexec,nosuid,nodev,size=32m \
    -v "$root:/app:ro" --entrypoint sh "$image" -c '
        set -eu
        for file in components/logging/PrivacyFileTarget.php config/web.php config/console.php \
            tests/security/logging-privacy.php views/restore/_js.php views/wizard/_js.php \
            views/send/send_js.php views/wallet/index_js.php views/users/manage-pin_js.php \
            views/users/manage-masterseed_js.php views/send/index.php views/send/qrcodescanner_js.php \
            views/layouts/_header.php views/layouts/wizard.php views/users/view.php \
            assets/WalletKeysAsset.php components/Erc20.php components/WalletView.php \
            controllers/SendController.php controllers/WalletController.php controllers/CertifyController.php \
            components/BlockCertConfig.php components/BlockCertClient.php components/BlockCertException.php \
            components/BlockCertSession.php messages/it-IT/app.php; do
            php -l "/app/$file"
        done
    '
