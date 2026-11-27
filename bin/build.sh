#!/bin/sh
# Crea dist/lu3g-booking.zip (cartella lu3g-booking/ all'interno), il pacchetto che WordPress installa e aggiorna.
# Esclude i file che servono solo allo sviluppo (git, script, automazioni).
set -e
cd "$(dirname "$0")/.."
rm -rf dist && mkdir -p dist/lu3g-booking
cp -R lu3g-booking.php uninstall.php readme.txt README.md includes assets languages dist/lu3g-booking/
(cd dist && zip -rq lu3g-booking.zip lu3g-booking -x '*.DS_Store')
rm -rf dist/lu3g-booking
echo "dist/lu3g-booking.zip"
