#!/usr/bin/env bash
#
# Envoie l'artefact vers le thème en production, sans jamais retirer un fichier
# encore utilisé.
#
# Incident du 2027-01-01 : 12 « Failed opening required […] inc/favicon.php » et
# « inc/seo/description-map.php » en 100 s. Deux causes cumulées :
#  - le checkout de la CI donne à tous les fichiers la date du jour, donc lftp
#    renvoyait tout le thème (~650 fichiers) à chaque déploiement ;
#  - sans --overwrite, lftp SUPPRIME le fichier distant avant de l'envoyer.
# Chaque `require` du bootstrap disparaissait donc un instant.
#
# Parade :
#  1. Une empreinte SHA-256 par fichier est gardée sur le serveur. Ce qui n'a pas
#     changé reçoit une date ancienne (lftp l'ignore à taille égale), le reste la
#     date du jour. Sans empreinte distante, tout est renvoyé.
#  2. --overwrite + xfer:use-temp-file : envoi sous un nom temporaire, puis
#     renommage. Il reste un instant très bref par fichier MODIFIÉ (le SFTP de
#     lftp retire l'ancien juste avant de renommer) : ce n'est pas atomique.
#  3. Trois passes : fichiers neufs, puis modifiés, puis suppressions. Un fichier
#     n'est jamais requis avant d'exister, ni supprimé tant qu'il est requis.
#
# L'empreinte est envoyée en dernier : après un échec en cours de route, le
# déploiement suivant renvoie ce qui manque.
#
# Variables : SFTP_HOST, SFTP_USER, LFTP_PASSWORD, REMOTE_PATH.
# LFTP_EXTRA (facultatif) : réglages lftp en plus, pour un banc de test.

set -euo pipefail

src="${1:-./_deploy}"
state=".deploy-sha256"
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

remote() {
	lftp --env-password -u "$SFTP_USER" "sftp://$SFTP_HOST" -e "
		set cmd:fail-exit yes;
		set sftp:auto-confirm yes;
		set net:timeout 20;
		set net:max-retries 3;
		set net:reconnect-interval-base 5;
		${LFTP_EXTRA:-}
		$1
		bye
	"
}

( cd "$src" && find . -type f ! -name '.DS_Store' -print0 | LC_ALL=C sort -z | xargs -0 sha256sum ) > "$work/new"

if ! remote "get $REMOTE_PATH/$state -o $work/old;" 2> /dev/null; then
	echo "Pas d'empreinte sur le serveur : envoi complet."
	: > "$work/old"
fi

LC_ALL=C sort "$work/old" > "$work/old.sorted"
LC_ALL=C sort "$work/new" > "$work/new.sorted"
LC_ALL=C comm -13 "$work/old.sorted" "$work/new.sorted" | cut -c67- > "$work/changed"

find "$src" -type f -exec touch -d '2000-01-01 00:00:00 UTC' {} +
while IFS= read -r file; do
	touch "$src/$file"
done < "$work/changed"
echo "$(wc -l < "$work/changed") fichier(s) neuf(s) ou modifié(s) sur $(wc -l < "$work/new")."

args="--verbose -x '(^|/)\.DS_Store\$' -x '^\.deploy-sha256\$' $src/ $REMOTE_PATH"
remote "
	set mirror:parallel-transfer-count 4;
	set xfer:use-temp-file yes;
	set xfer:temp-file-name .in.*;
	mirror -R --only-missing $args;
	mirror -R --overwrite $args;
	mirror -R --overwrite --delete $args;
	put $work/new -o $REMOTE_PATH/$state;
"
