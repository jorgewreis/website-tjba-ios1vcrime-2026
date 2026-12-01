#!/usr/bin/env bash
set -euo pipefail

raw="$(tr -d '\r' < VERSION | head -n 1 | sed 's/^[[:space:]]*//;s/[[:space:]]*$//')"
if [[ ! "$raw" =~ ^V\.\ ([0-9]+\.[0-9]+\.[0-9]+)$ ]]; then
  echo "::error::VERSION fora do formato esperado (V. N.N.N): ${raw}"
  exit 1
fi

tag="v${BASH_REMATCH[1]}"
sha="${GITHUB_SHA:?commit do deploy ausente}"

if git ls-remote --exit-code --tags origin "refs/tags/${tag}" >/dev/null 2>&1; then
  echo "Tag ${tag} já existe. Nada a publicar de novo."
  exit 0
fi

git -c user.name='github-actions[bot]' \
  -c user.email='41898282+github-actions[bot]@users.noreply.github.com' \
  tag -a "$tag" "$sha" -m "Produção ${tag}"
git push origin "refs/tags/${tag}"

gh release create "$tag" \
  --target "$sha" \
  --title "$tag" \
  --notes "Versão implantada em produção a partir de VERSION (${raw}). Commit ${sha}. As tags v26.00.0001 a v26.00.0005 permanecem históricas e não fazem parte deste esquema."
