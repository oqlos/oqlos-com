.PHONY: test lint validate serve publish

# New tests and PHP files are found by name; nothing has to be added here.
test:
	@set -e; for t in $(sort $(wildcard tests/test_*.php)); do echo "php $$t"; php "$$t"; done
	@set -e; for t in $(sort $(wildcard tests/test_*.py)); do echo "python3 $$t"; python3 "$$t"; done
	@set -e; for t in $(sort $(wildcard tests/test_*.sh)); do echo "bash $$t"; bash "$$t"; done

lint:
	@set -e; for f in $$(find app tests -name '*.php' | sort); do php -l "$$f"; done
	@set -e; for f in $(sort $(wildcard ssot/*.json)); do python3 -m json.tool "$$f" >/dev/null; echo "ok $$f"; done
	@set -e; for f in $(sort $(wildcard deploy/*.sh tests/*.sh)); do bash -n "$$f"; echo "ok $$f"; done

validate: lint
	PYTHONPATH=/home/tom/github/wellmanifest/project-ssot/src python3 -m project_ssot validate ssot/project.ssot.json
	@if [ -f /home/tom/github/wellmanifest/plesk/tools/check_projects.py ]; then \
		python3 /home/tom/github/wellmanifest/plesk/tools/check_projects.py --offline --projects infra/deploy; \
	fi

serve:
	php -S 127.0.0.1:8090 -t app/public app/public/index.php

publish: validate test
	bash deploy/publish-plesk.sh
