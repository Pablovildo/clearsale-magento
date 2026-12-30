#!/bin/sh
# Genera dist/clearsale-magento.zip con el último commit. Se descomprime en la raíz de Magento.
set -e
cd "$(dirname "$0")/.."
mkdir -p dist
git archive --format=zip --prefix=app/code/Csfm/ClearSale/ --add-file=LICENSE -o dist/clearsale-magento.zip HEAD:src
echo "dist/clearsale-magento.zip"
