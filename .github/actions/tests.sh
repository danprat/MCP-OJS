#!/bin/bash
#
# Tests of mcpOjs, sourced by pkp/pkp-github-actions (run-plugin-actions.sh) from the OJS folder,
# after OJS is installed with the PKP test dataset and served at http://localhost.
#
#  1. setup.php install: version row, tables, a second journal, plugin enabled in every journal
#  2. PHPUnit tests of the plugin (tests/*Test.php)
#  3. MCP over HTTP against the running OJS (tests/ci/mcp_test.py): auth, discovery, reading,
#     authorization, preview/confirm writes, SSE, role changes, Login As, revocation, audit
#  4. The Login As workflow (author, reviewer, editor) on the journals of tools/dev/seed.php
#  5. get_my_tasks along the life of a submission, on the same journals

set -e
PLUGIN_PATH=plugins/generic/mcpOjs

# pkp-github-actions names the folder after the repository; OJS needs the name in version.xml.
REPO_PATH="plugins/generic/${GITHUB_EVENT_HEAD_REPO_NAME:-mcpOjs}"
if [ "$REPO_PATH" != "$PLUGIN_PATH" ] && [ -f "$REPO_PATH/version.xml" ]; then
  mv "$REPO_PATH" "$PLUGIN_PATH"
fi

echo "::group::mcpOjs: PHPUnit"
php "${PLUGIN_PATH}/tests/ci/setup.php" install
php lib/pkp/lib/vendor/phpunit/phpunit/phpunit --bootstrap lib/pkp/tests/phpunit-bootstrap.php --no-configuration --testdox "${PLUGIN_PATH}/tests"
echo "::endgroup::"

echo "::group::mcpOjs: MCP over HTTP"
OJS_BASE="${BASEURL:-http://localhost}/index.php" python3 "${PLUGIN_PATH}/tests/ci/mcp_test.py"
echo "::endgroup::"

echo "::group::mcpOjs: Login As workflow"
php "${PLUGIN_PATH}/tools/dev/seed.php"
read -r _ TOKEN <<< "$(php "${PLUGIN_PATH}/tools/dev/admin.php" credential manager Impersonator journala all noconfirm impersonate | tail -n 1)"
OJS_BASE="${BASEURL:-http://localhost}/index.php" python3 "${PLUGIN_PATH}/tools/dev/impersonation_workflow_test.py" "$TOKEN"
echo "::endgroup::"

echo "::group::mcpOjs: get_my_tasks"
OJS_BASE="${BASEURL:-http://localhost}/index.php" python3 "${PLUGIN_PATH}/tests/ci/tasks_test.py"
echo "::endgroup::"

echo "::group::mcpOjs: correcting mistakes"
OJS_BASE="${BASEURL:-http://localhost}/index.php" python3 "${PLUGIN_PATH}/tests/ci/corrections_test.py"
echo "::endgroup::"

echo "::group::mcpOjs: editing workflow dates"
OJS_BASE="${BASEURL:-http://localhost}/index.php" python3 "${PLUGIN_PATH}/tests/ci/dates_test.py"
echo "::endgroup::"

echo "::group::mcpOjs: resources and prompts"
OJS_BASE="${BASEURL:-http://localhost}/index.php" python3 "${PLUGIN_PATH}/tests/ci/resources_prompts_test.py"
echo "::endgroup::"

# The workflow checks for this file, so that a run that skipped the tests cannot pass.
touch "${RUNNER_TEMP:-/tmp}/mcpojs-tests-done"
