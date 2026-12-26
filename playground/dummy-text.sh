#!/usr/bin/env bash
#
# Writes the project's own text into the dummies of a clinic's files.

source "$(dirname "$0")/files-helper.sh"

step "Write the configuration"
write_config <<'YAML'
sanitizer:
  profile: clinic

profiles:
  clinic:
    files:
      # The text of every dummy whose line has no text of its own.
      dummy:
        text: Removed by the clinic.
      map:
        # A web page gets a text of its own, with 2 lines.
        '**/*.html': {dummy: "This page is not in the test copy.\nAsk the web team for the real one."}
        'letters/**': {dummy: A letter to a patient was here.}
YAML

step "Create files with invented content"
remove_files
write_file "${before}/pages/team.html" <<'HTML'
<!DOCTYPE html>
<html lang="en">
<head><title>Team</title></head>
<body><p>Dr Nina Falk, +61 491 570 156</p></body>
</html>
HTML
write_file "${before}/lists/patients.csv" <<'CSV'
name,ward
Paul Winter,East
CSV
create_file "${before}/letters/invoice.pdf" "Paul Winter owes 85.00."
create_file "${before}/letters/referral.docx" "Paul Winter needs an X-ray."
create_file "${before}/scans/form.jpg" "Paul Winter, ward East" 600 300
create_file "${before}/archive.zip" "Paul Winter, East"
show_files "${before}"

step "Export a sanitized copy"
sanitizer_files export "${before}" "${after}"

step "Compare the files"
show_files "${before}" "${after}"

step "Open the files. The photo has the text too"
show_paths
