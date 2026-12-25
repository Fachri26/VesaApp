#!/usr/bin/env bash
# Pemeriksa pesan commit dan identitas penulis untuk hook lokal dan CI.
# Menolak trailer Co-Authored-By serta penanda atribusi AI; Signed-off-by manusia diterima.

set -euo pipefail

AI_MARKERS='generated-by|ai-assisted|claude|codex|copilot|gemini|chatgpt|openai|anthropic'

reject() {
    echo "Commit ditolak: $1" >&2
    exit 1
}

check_identity() {
    local value
    for value in "$@"; do
        if printf '%s' "$value" | grep -Eiq "(${AI_MARKERS})"; then
            reject "identitas penulis/committer memuat penanda atribusi AI."
        fi
    done
}

if [[ "${1:-}" == "--identity" ]]; then
    shift
    if [[ $# -lt 2 ]]; then
        echo "Pemakaian: $0 --identity <nama> <email> [nama] [email]" >&2
        exit 2
    fi
    check_identity "$@"
    exit 0
fi

if [[ $# -ne 1 ]]; then
    echo "Pemakaian: $0 <berkas-pesan-commit> | --identity <nama> <email> ..." >&2
    exit 2
fi

MESSAGE_FILE="$1"
if [[ ! -f "$MESSAGE_FILE" ]]; then
    echo "Berkas pesan commit tidak ditemukan: $MESSAGE_FILE" >&2
    exit 2
fi

line_number=0
while IFS= read -r line || [[ -n "$line" ]]; do
    line_number=$((line_number + 1))

    # Baris komentar dari template git tidak diperiksa.
    if [[ "$line" =~ ^[[:space:]]*# ]]; then
        continue
    fi

    # Signed-off-by manusia selalu diterima, termasuk bila namanya memuat kata yang mirip penanda.
    if [[ "$line" =~ ^[[:space:]]*[Ss][Ii][Gg][Nn][Ee][Dd]-[Oo][Ff][Ff]-[Bb][Yy][[:space:]]*: ]]; then
        continue
    fi

    if [[ "$line" =~ ^[[:space:]]*[Cc][Oo]-[Aa][Uu][Tt][Hh][Oo][Rr][Ee][Dd]-[Bb][Yy][[:space:]]*: ]]; then
        reject "trailer Co-Authored-By tidak diizinkan (baris ${line_number})."
    fi

    if printf '%s' "$line" | grep -Eiq "(${AI_MARKERS})"; then
        reject "penanda atribusi AI tidak diizinkan (baris ${line_number})."
    fi
done < "$MESSAGE_FILE"

exit 0
