.PHONY: test validate serve publish

test:
	php tests/test_site.php

validate:
	PYTHONPATH=/home/tom/github/wellmanifest/project-ssot/src python3 -m project_ssot validate ssot/project.ssot.json
	python3 -m json.tool ssot/legal-policy.json >/dev/null
	python3 -m json.tool ssot/product-catalog.json >/dev/null
	python3 -m json.tool ssot/saas-offer.json >/dev/null
	php -l app/lib/OqlosPageDsl.php
	php -l app/lib/OqlosRenderer.php
	php -l app/lib/OqlosAuth.php
	php -l app/public/index.php
	php -l app/admin/index.php
	php -l app/admin/api.php
	php -l app/admin/auth-callback.php

serve:
	php -S 127.0.0.1:8090 -t app/public app/public/index.php

publish: validate test
	bash deploy/publish-plesk.sh
