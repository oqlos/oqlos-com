.PHONY: test validate serve publish

test:
	php tests/test_site.php

validate:
	PYTHONPATH=/home/tom/github/wellmanifest/project-ssot/src python3 -m project_ssot validate ssot/project.ssot.json
	php -l app/lib/OqlosPageDsl.php
	php -l app/lib/OqlosRenderer.php
	php -l app/public/index.php

serve:
	php -S 127.0.0.1:8090 -t app/public app/public/index.php

publish: validate test
	bash deploy/publish-plesk.sh
