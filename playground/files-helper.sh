# shellcheck shell=bash
#
# Helpers for the files scenarios. A scenario sources this file with its own
# options.

source "$(dirname "${BASH_SOURCE[0]}")/helper.sh"

files="${output}/$(basename "$0" .sh)"
before="${files}/before"
after="${files}/after"

# Keep the dummies out of the user's own cache.
export SANITIZER_CACHE_DIR="${files}/cache"

# Remove the files of the previous run.
remove_files() {
  rm -rf "${files}"
}

# Write standard input to a file, and create its directory.
write_file() {
  mkdir -p "$(dirname "$1")"
  cat > "$1"
}

# Create a photo, a PDF, a Word document or an archive that shows a text.
create_file() {
  mkdir -p "$(dirname "$1")"
  php playground/create-file.php "$@"
}

# Show the type, the size and the text of each file, with its copy beside it.
show_files() {
  php playground/show-files.php "$@"
}

# Print and run "check files" or "export files".
sanitizer_files() {
  local command="$1"
  shift

  (
    set -x
    "${SANITIZER:-bin/sanitizer}" "${command}" files --config="${config}" "$@"
  )
}

# Print the paths of the original files and of their copies.
show_paths() {
  echo "Original files:  ${PWD}/${before}"
  echo "Sanitized files: ${PWD}/${after}"
}
