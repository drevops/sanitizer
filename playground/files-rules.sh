#!/usr/bin/env bash
#
# Sanitizes the files of a club with each kind of action in 1 configuration.

source "$(dirname "$0")/files-helper.sh"

step "Write the configuration"
write_config <<'YAML'
sanitizer:
  profile: club

profiles:
  club:
    files:
      map:
        # The logo is public, so the copy has the real one.
        'logo.svg': keep
        # Each photo becomes a gray image of the same width and height.
        'photos/**': dummy
        # The copy has the project's own empty form in place of the filled ones.
        # The path starts from the directory of this file.
        'forms/*.pdf': {file: files-rules/project/empty-form.pdf}
        # The exports aren't in the copy at all.
        'exports/**': exclude
        # No line matches the letters and the pages, so they become dummies too.
YAML

step "Create files with invented content"
remove_files
write_file "${before}/logo.svg" <<'SVG'
<svg xmlns="http://www.w3.org/2000/svg" width="240" height="80"><rect width="240" height="80" fill="#285a8c"/><text x="20" y="50" font-size="28" fill="#fff">Rowing Club</text></svg>
SVG
write_file "${before}/pages/contacts.html" <<'HTML'
<!DOCTYPE html>
<html lang="en">
<head><title>Contacts</title></head>
<body><p>Call Mia Torres on +61 491 570 006.</p></body>
</html>
HTML
create_file "${before}/photos/team.jpg" "Mia Torres and Omar Reid" 640 400
create_file "${before}/forms/join-17.pdf" "Name: Mia Torres. Born: 4 May 1990."
create_file "${before}/letters/warning.docx" "Dear Omar Reid, your membership fee is late."
create_file "${before}/exports/members.zip" "Mia Torres, mia@mail.example"
create_file "${files}/project/empty-form.pdf" "Name: ________ Born: ________"
show_files "${before}"

step "Export a sanitized copy"
sanitizer_files export "${before}" "${after}"

step "Compare the files"
show_files "${before}" "${after}"

step "Open the files"
show_paths
