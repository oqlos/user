.PHONY: validate test publish check

PROJECT_SSOT_SRC ?= /home/tom/github/wellmanifest/project-ssot/src

validate:
	@if [ -d "$(PROJECT_SSOT_SRC)" ]; then \
		PYTHONPATH="$(PROJECT_SSOT_SRC)" python3 -m project_ssot validate ssot/project.ssot.json; \
	elif python3 -c "import project_ssot" 2>/dev/null; then \
		python3 -m project_ssot validate ssot/project.ssot.json; \
	else \
		python3 -c "import json; d = json.load(open('ssot/project.ssot.json', encoding='utf-8')); assert isinstance(d, dict) and d; print('ok (json fallback)')"; \
	fi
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
