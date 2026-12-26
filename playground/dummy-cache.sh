#!/usr/bin/env bash
#
# Exports the files of a gallery 2 times with 1 cache.

source "$(dirname "$0")/files-helper.sh"

cache="${files}/cache"

# Print the number and the name of each saved dummy. A dummy that is saved again
# is a new file, so it gets another number.
list_cache() {
  local entry
  for entry in "${cache}"/dummy-*; do ls -i "${entry}"; done
}

# Print where each file of a copy came from. A saved dummy is a checksum of 64
# characters and then the content.
show_sources() {
  local file entry source

  while read -r file; do
    source="not in the cache"

    for entry in "${cache}"/dummy-*; do
      if tail -c +65 "${entry}" | cmp -s - "${file}"; then
        source="new in this run"
        if grep -qxF "$(ls -i "${entry}")" <<< "${first_run}"; then source="saved by the first run"; fi
      fi
    done

    printf '%-25s %s\n' "${file#"${after}/"}" "${source}"
  done < <(find "${after}" -type f | sort)
}

step "Write the configuration"
write_config <<'YAML'
sanitizer:
  profile: gallery

profiles:
  gallery:
    files:
      map:
        'photos/**': {dummy: A photo was here.}
YAML

step "Create files with invented content"
remove_files
create_file "${before}/photos/opening.jpg" "Lena Hart at the opening" 640 400
create_file "${before}/photos/dinner.jpg" "Lena Hart at the dinner" 640 400
create_file "${before}/contract.pdf" "Lena Hart sells 2 paintings."
create_file "${before}/guests.docx" "Lena Hart, Hugo Bell"
show_files "${before}"

step "Export a sanitized copy. The cache is empty, so the run saves its dummies"
sanitizer_files export --cache-dir="${cache}" "${before}" "${files}/after-first-run"
first_run="$(list_cache)"

step "Show the saved dummies. The 2 photos have the same size, so they share 1"
echo "${first_run}"

step "Add 3 files. Only the portrait has a new size"
create_file "${before}/photos/auction.jpg" "Hugo Bell at the auction" 640 400
create_file "${before}/photos/portrait.jpg" "Hugo Bell" 300 500
create_file "${before}/receipt.pdf" "Hugo Bell paid 900.00."
show_files "${before}"

step "Export again with the same cache"
sanitizer_files export --cache-dir="${cache}" "${before}" "${after}"

step "Show where each dummy of the second run came from"
sources="$(show_sources)"
echo "${sources}"
[ "$(grep -c 'saved by the first run' <<< "${sources}")" -eq 6 ]
[ "$(grep -c 'new in this run' <<< "${sources}")" -eq 1 ]

step "Compare the files"
show_files "${before}" "${after}"

step "Open the files"
show_paths
