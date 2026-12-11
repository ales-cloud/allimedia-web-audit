#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
bash scripts/test-production-security.sh > storage/logs/production-security-phase10.log 2>&1
bash scripts/test-capacity.sh
bash scripts/test-leads.sh > storage/logs/leads-phase10-recovery-final.log 2>&1
# Zachováváme všechny existující regresní sady a jejich sekvenční testovací DB.
bash scripts/test-phase8.sh
printf '%s\n' 'Regrese fáze 10 dokončena; nový release a instalační ZIP se ověřují samostatně.'
