.PHONY: validate test publish check

validate:
	PYTHONPATH=/home/tom/github/wellmanifest/project-ssot/src python3 -m project_ssot validate ssot/project.ssot.json
	@if [ -f /home/tom/github/wellmanifest/plesk/tools/check_projects.py ]; then \
		python3 /home/tom/github/wellmanifest/plesk/tools/check_projects.py --offline --projects infra/deploy; \
	fi
	php -l app/lib/UserConfig.php
	php -l app/lib/UserCatalog.php
	php -l app/lib/UserAuth.php
	php -l app/lib/UserStore.php
	php -l app/lib/PayClient.php
	php -l app/lib/NipLookup.php
	php -l app/lib/UserRenderer.php
	php -l app/public/index.php
	php -l app/public/auth-callback.php
	php -l app/public/api.php

test: validate
	php tests/test_user.php

publish: validate test
	bash deploy/publish-plesk.sh

check: test
	wellman check
