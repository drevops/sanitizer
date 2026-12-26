#!/usr/bin/env bash
#
# Checks the files rules, and exports the files with the same rules.

source "$(dirname "$0")/files-helper.sh"

step "Write the configuration"
write_config <<'YAML'
sanitizer:
  profile: school

profiles:
  school:
    files:
      map:
        'menu.pdf': keep
        'reports/**': {dummy: This report was removed.}
        # The last line that matches a file wins.
        'reports/drafts/**': exclude
        # A typing mistake. No file matches it, so the check lists this line.
        'phtos/**': exclude
YAML

step "Create files with invented content"
remove_files
create_file "${before}/menu.pdf" "Monday: soup. Tuesday: pasta."
create_file "${before}/photos/class.png" "Ella Brandt, class 4B" 480 320
create_file "${before}/reports/pupil-12.docx" "Ella Brandt is often late."
write_file "${before}/reports/overview.html" <<'HTML'
<!DOCTYPE html>
<html lang="en">
<head><title>Overview</title></head>
<body><p>Ella Brandt: 72 points.</p></body>
</html>
HTML
create_file "${before}/reports/drafts/marks.zip" "Ella Brandt, 72 points"
show_files "${before}"

step "Check the rules. This writes no copy"
sanitizer_files check "${before}"
[ ! -e "${after}" ]

step "Export a sanitized copy with the same rules"
sanitizer_files export "${before}" "${after}"

step "Compare the files with the actions that the check printed"
show_files "${before}" "${after}"

step "Open the files"
show_paths
