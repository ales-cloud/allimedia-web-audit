#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
# Sdílená testovací DB vyžaduje sekvenční pilot a existující regresní runner.
bash scripts/test-leads.sh > storage/logs/leads-phase9.log 2>&1
bash scripts/test-phase8.sh
printf '%s\n' 'Regrese fáze 9 prošla; distribuční ZIP a archiv se ověřují samostatně.'
