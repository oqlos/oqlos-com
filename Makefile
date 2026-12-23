.PHONY: test validate serve publish

test:
	php tests/test_site.php
	php tests/test_config_dsl.php
	php tests/test_read_tokens.php
	php tests/test_device_tokens.php
	php tests/test_data_store.php
	php tests/test_uribus_logs.php
	python3 tests/test_data_token.py
	php tests/test_language_registry.php

validate:
	PYTHONPATH=/home/tom/github/wellmanifest/project-ssot/src python3 -m project_ssot validate ssot/project.ssot.json
	python3 -m json.tool ssot/legal-policy.json >/dev/null
	python3 -m json.tool ssot/product-catalog.json >/dev/null
	python3 -m json.tool ssot/saas-offer.json >/dev/null
	python3 -m json.tool ssot/language-registry.json >/dev/null
	@if [ -f /home/tom/github/wellmanifest/plesk/tools/check_projects.py ]; then \
		python3 /home/tom/github/wellmanifest/plesk/tools/check_projects.py --offline --projects infra/deploy; \
	fi
	php -l app/lib/OqlosPageDsl.php
	php -l app/lib/OqlosConfigDsl.php
	php -l app/lib/OqlosRenderer.php
	php -l app/lib/OqlosAuth.php
	php -l app/lib/OqlosReadTokens.php
	php -l app/lib/OqlosDeviceTokens.php
	php -l app/lib/OqlosDataStore.php
	php -l app/lib/OqlosUribusLogs.php
	php -l app/public/index.php
	php -l app/api/index.php
	php -l app/admin/index.php
	php -l app/admin/api.php
	php -l app/admin/auth-callback.php

serve:
	php -S 127.0.0.1:8090 -t app/public app/public/index.php

publish: validate test
	bash deploy/publish-plesk.sh
