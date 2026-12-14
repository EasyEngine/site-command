Feature: Check the PHP compatibility of a site's code
  `ee site php-compat` scans wp and php sites with the easyengine/compat-scanner image. Every scan scenario needs core's img-versions.json to pin that image, and the image locally or pullable ("the compat-scanner image is available").
  Fixtures are written as root and made world-readable, since the scanner reads the code as uid 33. Commands whose output holds findings run "without logging it" where ee.log is checked, because "I run" copies a command's output into ee.log.

  @wp
  Scenario: The JSON summary of a WordPress site
    Given "ee" is installed
    And the compat-scanner image is available
    And the site "bh-site-command-180.test" exists, created with "--type=wp"
    And I write "<?php\n/**\n * Plugin Name: Compat Fixture\n * Version: 1.0\n */\n$f = create_function( '', 'return 1;' );\neach( $a );\n" to the file "{SITES_DIR}/bh-site-command-180.test/app/htdocs/wp-content/plugins/compat-fixture/compat-fixture.php"
    And I make everything under "{SITES_DIR}/bh-site-command-180.test/app/htdocs/wp-content/plugins/compat-fixture" readable by everyone
    When I note the size of the file "{EE_ROOT_DIR}/logs/ee.log"
    And I run 'bin/ee site php-compat bh-site-command-180.test --php=8.4 --format=json'
    Then the command should succeed
    And STDOUT should be valid JSON
    # Only the document: the estimate a table check runs first never happens here.
    And STDOUT should match "/^\{.*\}\n?$/"
    And STDERR should be empty
    And what was appended to the file "{EE_ROOT_DIR}/logs/ee.log" since its size was noted should contain "php-compat scan of bh-site-command-180.test for PHP 8.4: status ok"
    And what was appended to the file "{EE_ROOT_DIR}/logs/ee.log" since its size was noted should not contain "php-compat estimate of"
    And the JSON field "v" in STDOUT should be "1"
    And the JSON field "status" in STDOUT should be "ok"
    And the JSON field "site" in STDOUT should be "bh-site-command-180.test"
    And the JSON field "target" in STDOUT should be "8.4"
    And the JSON field "safe_to_upgrade" in STDOUT should be "false"
    And STDOUT should match "/"errors":[1-9]/"
    And the JSON field "tool.image" in STDOUT should contain "easyengine/compat-scanner:"
    And STDOUT should not contain "findings"
    And STDOUT should not contain "create_function"
    And STDOUT should not contain "report"
    And the directory "{EE_ROOT_DIR}/tmp/php-compat/bh-site-command-180.test" should not exist
    And the docker container "ee-php-compat-bh-site-command-180.test" should not exist

  @wp
  Scenario: The table says how long the check should take, then starts with the verdict line and ends with the static-analysis line
    Given "ee" is installed
    And the compat-scanner image is available
    And the site "bh-site-command-180.test" exists, created with "--type=wp"
    And I write "<?php\n/**\n * Plugin Name: Compat Fixture\n * Version: 1.0\n */\n$f = create_function( '', 'return 1;' );\neach( $a );\n" to the file "{SITES_DIR}/bh-site-command-180.test/app/htdocs/wp-content/plugins/compat-fixture/compat-fixture.php"
    And I make everything under "{SITES_DIR}/bh-site-command-180.test/app/htdocs/wp-content/plugins/compat-fixture" readable by everyone
    When I run 'bin/ee site php-compat bh-site-command-180.test --php=8.4'
    Then the command should succeed
    # Progress goes to stderr, so stdout holds only the result.
    And STDERR should match "/Estimating how long the check of bh-site-command-180\.test for PHP 8\.4 will take\. This can take a minute or two\.\nIt should take about \d+ (seconds?|minutes?) \(\d+ to \d+\): [\d,]+ PHP files?, \d[\d.]* [KM]B, [\d,]+ components?\.\nChecking bh-site-command-180\.test for PHP 8\.4\. To stop it, run: ee site php-compat bh-site-command-180\.test --cancel\n\n/"
    And STDOUT should match "/^Not safe to upgrade bh-site-command-180\.test to PHP 8\.4: \d+ errors? in \d+ components?\. \d+ warnings?\. \d+ files? checked\.\n/"
    And STDOUT should contain "Compat Fixture 1.0 (plugin compat-fixture): 2 errors, "
    And STDOUT should contain "  compat-fixture.php:6"
    And STDOUT should contain "    PHPCompatibility.FunctionUse.RemovedFunctions.create_functionDeprecatedRemoved"
    And STDOUT should contain "  compat-fixture.php:7"
    And STDOUT should contain "    PHPCompatibility.FunctionUse.RemovedFunctions.eachDeprecatedRemoved"
    And STDOUT should match "/\nThis is static analysis with PHPCompatibility [^\n]+\. Its coverage isn't complete and it can't see breakage that only shows at runtime\.\n$/"
    And the directory "{EE_ROOT_DIR}/tmp/php-compat/bh-site-command-180.test" should not exist

  @wp
  Scenario: A WordPress site's verdict covers what was checked, and core by its version
    Given the compat-scanner image is available
    And the site "bh-site-command-193.test" exists, created with "--type=wp"
    # Pinned to a branch in the check's table, whatever WordPress the site got; quoted as WordPress writes it.
    When I run 'sed -i "s#^.wp_version = .*#\$wp_version = \x276.8.3\x27;#" {SITES_DIR}/bh-site-command-193.test/app/htdocs/wp-includes/version.php'
    Then the command should succeed
    When I run 'bin/ee site php-compat bh-site-command-193.test --php=8.4 --format=json'
    Then the command should succeed
    And the JSON field "status" in STDOUT should be "ok"
    And the JSON field "wordpress.supports" in STDOUT should be "true"
    And the JSON field "checked.dir" in STDOUT should contain "bh-site-command-193.test/app"
    And the JSON field "wordpress.core_files_checked" in STDOUT should be "false"
    And STDOUT should not contain "only its version is checked"
    When I run 'bin/ee site php-compat bh-site-command-193.test --php=8.4'
    Then the command should succeed
    And STDOUT should not contain "Safe to upgrade"
    And STDOUT should contain "WordPress core files (only its version is checked)"
    # A WordPress too old for the target is never fine, whatever the scan finds.
    When I run 'sed -i "s#^.wp_version = .*#\$wp_version = \x276.1.1\x27;#" {SITES_DIR}/bh-site-command-193.test/app/htdocs/wp-includes/version.php'
    Then the command should succeed
    When I run 'bin/ee site php-compat bh-site-command-193.test --php=8.4 --format=json --output={TMP}/report-193.json'
    Then the command should succeed
    And the JSON field "safe_to_upgrade" in STDOUT should be "false"
    And the JSON field "wordpress.version" in STDOUT should be "6.1.1"
    And the JSON file "{TMP}/report-193.json" should hold every field of the STDOUT JSON except "report,report_bytes"
    When I run 'bin/ee site php-compat bh-site-command-193.test --php=8.4'
    Then the command should succeed
    And STDOUT should contain "WordPress 6.1 doesn't support PHP 8.4; update WordPress to at least 6.7 first"
    # A PHP version WordPress hasn't declared support for can't be confirmed.
    When I run 'bin/ee site php-compat bh-site-command-193.test --php=8.6 --format=json --output={TMP}/report-193.json'
    Then the command should succeed
    And the JSON field "wordpress.supports" in STDOUT should be null
    And the JSON field "safe_to_upgrade" in STDOUT should be null
    And the JSON file "{TMP}/report-193.json" should hold every field of the STDOUT JSON except "report,report_bytes"
    When I run 'bin/ee site php-compat bh-site-command-193.test --php=8.6'
    Then the command should succeed
    And STDOUT should contain "WordPress hasn't declared support for PHP 8.6 yet"
    And STDOUT should not contain "Safe to upgrade"

  Scenario: The JSON summary of a php site
    Given the compat-scanner image is available
    And the site "bh-site-command-181.test" exists, created with "--type=php"
    And I write "<?php\n$f = create_function( '', 'return 1;' );\neach( $a );\n" to the file "{SITES_DIR}/bh-site-command-181.test/app/htdocs/legacy/legacy.php"
    And I make everything under "{SITES_DIR}/bh-site-command-181.test/app/htdocs/legacy" readable by everyone
    When I run 'bin/ee site php-compat bh-site-command-181.test --php=8.4 --format=json'
    Then the command should succeed
    And STDOUT should be valid JSON
    And STDOUT should match "/^\{.*\}\n?$/"
    And the JSON field "status" in STDOUT should be "ok"
    And the JSON field "site" in STDOUT should be "bh-site-command-181.test"
    And the JSON field "target" in STDOUT should be "8.4"
    And the JSON field "safe_to_upgrade" in STDOUT should be "false"
    And the JSON field "errors" in STDOUT should be "2"
    And the JSON field "components_with_errors" in STDOUT should be "1"
    And STDOUT should not contain "findings"
    And STDOUT should not contain "report"
    And the directory "{EE_ROOT_DIR}/tmp/php-compat/bh-site-command-181.test" should not exist
    And the docker container "ee-php-compat-bh-site-command-181.test" should not exist

  Scenario: The table of a php site without errors says what was checked, never "safe"
    Given the compat-scanner image is available
    And the site "bh-site-command-184.test" exists, created with "--type=php"
    And I write "<?php\nfunction bh_compat_ok() { return 1; }\n" to the file "{SITES_DIR}/bh-site-command-184.test/app/htdocs/clean/ok.php"
    And I make everything under "{SITES_DIR}/bh-site-command-184.test/app/htdocs/clean" readable by everyone
    When I run 'bin/ee site php-compat bh-site-command-184.test --php=8.4'
    Then the command should succeed
    And STDOUT should match "/^No PHP 8\.4 (problems|errors) found in the \d+ files? checked in bh-site-command-184\.test \(all PHP in [^)]+\/app\)\.( \d+ warnings?\.)?\n/"
    And STDOUT should not contain "Safe to upgrade"
    And STDOUT should not contain "WordPress core"
    And STDOUT should match "/\nThis is static analysis with PHPCompatibility [^\n]+\. Its coverage isn't complete and it can't see breakage that only shows at runtime\.\n$/"

  # Off, PHP prints the template as text; on, it runs each(), which PHP 8.0 removed.
  Scenario: short_open_tag from the site's PHP config decides whether short-tag code is checked
    Given the compat-scanner image is available
    And the site "bh-site-command-197.test" exists, created with "--type=php"
    And I write "<?php\ninclude __DIR__ . '/views/list.tpl';\n" to the file "{SITES_DIR}/bh-site-command-197.test/app/htdocs/sot/index.php"
    And I write "<html>\n<? $a = [ 1 ]; each( $a ); ?>\n" to the file "{SITES_DIR}/bh-site-command-197.test/app/htdocs/sot/views/list.tpl"
    And I make everything under "{SITES_DIR}/bh-site-command-197.test/app/htdocs/sot" readable by everyone
    And I write "short_open_tag = Off\n" to the file "{SITES_DIR}/bh-site-command-197.test/config/php/php/conf.d/zz-short-tags.ini"
    When I run 'bin/ee site php-compat bh-site-command-197.test --php=8.4 --format=json'
    Then the command should succeed
    And the JSON field "status" in STDOUT should be "ok"
    And the JSON field "safe_to_upgrade" in STDOUT should be "true"
    When I write "short_open_tag = On\n" to the file "{SITES_DIR}/bh-site-command-197.test/config/php/php/conf.d/zz-short-tags.ini"
    And I run 'bin/ee site php-compat bh-site-command-197.test --php=8.4 --format=json'
    Then the command should succeed
    And the JSON field "status" in STDOUT should be "ok"
    And the JSON field "safe_to_upgrade" in STDOUT should not be "true"
    # PHP CLI (wp-cli, cron) reads no pool, so the ini On holds over a pool's php_admin_flag off.
    When I write "[www]\nphp_admin_flag[short_open_tag] = off\n" to the file "{SITES_DIR}/bh-site-command-197.test/config/php/php-fpm.d/zz-short-tags.conf"
    And I run 'bin/ee site php-compat bh-site-command-197.test --php=8.4 --format=json --output={TMP}/sot-pool-off.json'
    Then the command should succeed
    And the JSON field "status" in STDOUT should be "ok"
    And the JSON field "safe_to_upgrade" in STDOUT should not be "true"
    And the JSON field "files_not_checked" in STDOUT should be "1"
    And the file "{TMP}/sot-pool-off.json" should contain ""file":"views/list.tpl","reason":"php_tag""
    # With the ini Off, a pool's php_admin_flag on decides.
    When I write "short_open_tag = Off\n" to the file "{SITES_DIR}/bh-site-command-197.test/config/php/php/conf.d/zz-short-tags.ini"
    And I write "[www]\nphp_admin_flag[short_open_tag] = on\n" to the file "{SITES_DIR}/bh-site-command-197.test/config/php/php-fpm.d/zz-short-tags.conf"
    And I run 'bin/ee site php-compat bh-site-command-197.test --php=8.4 --format=json --output={TMP}/sot-pool-on.json'
    Then the command should succeed
    And the JSON field "status" in STDOUT should be "ok"
    And the JSON field "safe_to_upgrade" in STDOUT should not be "true"
    And the JSON field "files_not_checked" in STDOUT should be "1"
    And the file "{TMP}/sot-pool-on.json" should contain ""file":"views/list.tpl","reason":"php_tag""

  Scenario: --output writes a root-owned 0600 report that matches the summary
    Given the compat-scanner image is available
    And the site "bh-site-command-181.test" exists, created with "--type=php"
    And I write "<?php\n$f = create_function( '', 'return 1;' );\neach( $a );\n" to the file "{SITES_DIR}/bh-site-command-181.test/app/htdocs/legacy/legacy.php"
    And I make everything under "{SITES_DIR}/bh-site-command-181.test/app/htdocs/legacy" readable by everyone
    # A file already at the path is replaced.
    And I write "stale" to the file "{TMP}/report.json"
    When I run 'bin/ee site php-compat bh-site-command-181.test --php=8.4 --format=json --output={TMP}/report.json'
    Then the command should succeed
    And the JSON field "status" in STDOUT should be "ok"
    And the JSON field "safe_to_upgrade" in STDOUT should be "false"
    And the JSON field "report" in STDOUT should be "{TMP}/report.json"
    And the JSON field "report_bytes" in STDOUT should be the size of the file "{TMP}/report.json"
    And the file "{TMP}/report.json" should be owned by uid 0 with mode 0600
    And the JSON file "{TMP}/report.json" should hold every field of the STDOUT JSON except "report,report_bytes"
    And the file "{TMP}/report.json" should not contain "stale"
    And the file "{TMP}/report.json" should contain "PHPCompatibility.FunctionUse.RemovedFunctions.create_functionDeprecatedRemoved"
    And STDOUT should not contain "create_function"
    And the directory "{EE_ROOT_DIR}/tmp/php-compat/bh-site-command-181.test" should not exist

  Scenario: A table check without --output keeps the full report for the site, and a JSON check keeps none
    Given the compat-scanner image is available
    And the site "bh-site-command-195.test" exists, created with "--type=php"
    And I write "<?php\n$f = create_function( '', 'return 1;' );\n" to the file "{SITES_DIR}/bh-site-command-195.test/app/htdocs/legacy/legacy.php"
    And I make everything under "{SITES_DIR}/bh-site-command-195.test/app/htdocs/legacy" readable by everyone
    When I run 'bin/ee site php-compat bh-site-command-195.test --php=8.4 --format=json'
    Then the command should succeed
    And STDOUT should not contain "report"
    And the directory "{EE_ROOT_DIR}/logs/php-compat/bh-site-command-195.test" should not exist
    When I run 'bin/ee site php-compat bh-site-command-195.test --php=8.4 --estimate'
    Then the directory "{EE_ROOT_DIR}/logs/php-compat/bh-site-command-195.test" should not exist
    When I run 'bin/ee site php-compat bh-site-command-195.test --php=8.4'
    Then the command should succeed
    And STDOUT should match "#\nFull report: {EE_ROOT_DIR}/logs/php-compat/bh-site-command-195\.test/\d{8}-\d{6}-php8\.4\.json\n#"
    When I run 'stat -c "%u %a %n" {EE_ROOT_DIR}/logs/php-compat {EE_ROOT_DIR}/logs/php-compat/bh-site-command-195.test {EE_ROOT_DIR}/logs/php-compat/bh-site-command-195.test/*.json'
    Then STDOUT should match "#^0 700 [^\n]+/logs/php-compat\n0 700 [^\n]+/bh-site-command-195\.test\n0 600 [^\n]+-php8\.4\.json\n$#"
    When I run 'grep -c create_functionDeprecatedRemoved {EE_ROOT_DIR}/logs/php-compat/bh-site-command-195.test/*.json'
    Then STDOUT should be exactly:
      """
      1
      """

  Scenario: A site keeps its five newest reports, and deleting the site removes them
    Given the compat-scanner image is available
    And the site "bh-site-command-204.test" exists, created with "--type=php"
    And I write "" to the file "{EE_ROOT_DIR}/logs/php-compat/bh-site-command-204.test/20260101-000000-php8.4.json"
    And I write "" to the file "{EE_ROOT_DIR}/logs/php-compat/bh-site-command-204.test/20260102-000000-php8.4.json"
    And I write "" to the file "{EE_ROOT_DIR}/logs/php-compat/bh-site-command-204.test/20260103-000000-php8.4.json"
    And I write "" to the file "{EE_ROOT_DIR}/logs/php-compat/bh-site-command-204.test/20260104-000000-php8.4.json"
    And I write "" to the file "{EE_ROOT_DIR}/logs/php-compat/bh-site-command-204.test/20260105-000000-php8.4.json"
    When I run 'bin/ee site php-compat bh-site-command-204.test --php=8.4'
    Then the command should succeed
    And the file "{EE_ROOT_DIR}/logs/php-compat/bh-site-command-204.test/20260101-000000-php8.4.json" should not exist
    And the file "{EE_ROOT_DIR}/logs/php-compat/bh-site-command-204.test/20260102-000000-php8.4.json" should exist
    When I run 'bin/ee site delete bh-site-command-204.test --yes'
    Then the command should succeed
    And the directory "{EE_ROOT_DIR}/logs/php-compat/bh-site-command-204.test" should not exist

  Scenario: ee.log holds no finding text after a check with findings
    Given the compat-scanner image is available
    And the site "bh-site-command-181.test" exists, created with "--type=php"
    And I write "<?php\n$f = create_function( '', 'return 1;' );\neach( $a );\n" to the file "{SITES_DIR}/bh-site-command-181.test/app/htdocs/legacy/legacy.php"
    And I make everything under "{SITES_DIR}/bh-site-command-181.test/app/htdocs/legacy" readable by everyone
    When I note the size of the file "{EE_ROOT_DIR}/logs/ee.log"
    And I run 'bin/ee site php-compat bh-site-command-181.test --php=8.4' without logging it
    Then the command should succeed
    And STDOUT should contain "PHPCompatibility.FunctionUse.RemovedFunctions.create_functionDeprecatedRemoved"
    And STDOUT should contain "legacy.php:2"
    # Proves the run did log to ee.log, so the checks below can't pass on an empty log.
    And what was appended to the file "{EE_ROOT_DIR}/logs/ee.log" since its size was noted should contain "php-compat scan of bh-site-command-181.test for PHP 8.4: status ok"
    And what was appended to the file "{EE_ROOT_DIR}/logs/ee.log" since its size was noted should contain "php-compat estimate of bh-site-command-181.test for PHP 8.4: status ok"
    And what was appended to the file "{EE_ROOT_DIR}/logs/ee.log" since its size was noted should not contain "create_function"
    And what was appended to the file "{EE_ROOT_DIR}/logs/ee.log" since its size was noted should not contain "RemovedFunctions"
    And what was appended to the file "{EE_ROOT_DIR}/logs/ee.log" since its size was noted should not contain "legacy.php"

  Scenario: --output refuses /dev/null and other paths that aren't regular files, before anything runs
    Given the site "bh-site-command-181.test" exists, created with "--type=php"
    And I link "{TMP}/null-link" to "/dev/null"
    When I run 'bin/ee site php-compat bh-site-command-181.test --php=8.4 --output=/dev/null'
    Then the command should fail
    And STDERR should contain "--output can't be in /dev: /dev/null"
    And /dev/null should still be the null device
    When I run 'bin/ee site php-compat bh-site-command-181.test --php=8.4 --output=/dev/stdout'
    Then the command should fail
    And STDERR should contain "--output can't be in /dev: /dev/stdout"
    When I run 'bin/ee site php-compat bh-site-command-181.test --php=8.4 --output={TMP}/null-link'
    Then the command should fail
    And STDERR should contain "--output is not a regular file: {TMP}/null-link"
    And /dev/null should still be the null device
    And the symlink "{TMP}/null-link" should exist
    And the docker container "ee-php-compat-bh-site-command-181.test" should not exist
    # Anyone could swap entries in a world-writable directory without the sticky bit.
    When I run 'mkdir -p {TMP}/open && chmod 0777 {TMP}/open'
    And I run 'bin/ee site php-compat bh-site-command-181.test --php=8.4 --output={TMP}/open/r.json'
    Then the command should fail
    And STDERR should contain "--output can't be in a directory everyone can write unless it is sticky like /tmp: {TMP}/open"

  Scenario: --output may be a directory another user owns
    Given the compat-scanner image is available
    And the site "bh-site-command-181.test" exists, created with "--type=php"
    And I write "<?php\neach( $a );\n" to the file "{SITES_DIR}/bh-site-command-181.test/app/htdocs/legacy/legacy.php"
    And I make everything under "{SITES_DIR}/bh-site-command-181.test/app/htdocs/legacy" readable by everyone
    When I run 'mkdir -p {TMP}/home-u && chown 1000:1000 {TMP}/home-u && chmod 0755 {TMP}/home-u'
    And I run 'bin/ee site php-compat bh-site-command-181.test --php=8.4 --format=json --output={TMP}/home-u/r.json'
    Then the command should succeed
    And the JSON field "status" in STDOUT should be "ok"
    And the file "{TMP}/home-u/r.json" should be owned by uid 0 with mode 0600

  @wp
  Scenario: A --public-dir site whose record lost its public dir is checked where nginx serves it, from inside the site directory
    Given the compat-scanner image is available
    And the site "bh-site-command-185.test" exists, created with "--type=wp --public-dir=current"
    And I write "<?php\n/**\n * Plugin Name: Compat Fixture\n * Version: 1.0\n */\n$f = create_function( '', 'return 1;' );\n" to the file "{SITES_DIR}/bh-site-command-185.test/app/htdocs/current/wp-content/plugins/compat-fixture/compat-fixture.php"
    And I make everything under "{SITES_DIR}/bh-site-command-185.test/app/htdocs/current/wp-content/plugins/compat-fixture" readable by everyone
    # The record a user's server had: nginx still serves htdocs/current.
    And I set the "site_container_fs_path" field of site "bh-site-command-185.test" in the database to "/var/www/htdocs"
    When I run 'cd {SITES_DIR}/bh-site-command-185.test && {EE} site php-compat --php=8.4 --format=json'
    Then the command should succeed
    And STDOUT should match "/^\{.*\}\n?$/"
    And the JSON field "status" in STDOUT should be "ok"
    And the JSON field "site" in STDOUT should be "bh-site-command-185.test"
    And the JSON field "safe_to_upgrade" in STDOUT should be "false"
    And STDERR should contain "EE's record of bh-site-command-185.test has /var/www/htdocs as its public directory, but nginx serves /var/www/htdocs/current"
    # EE's own admin-tools.conf and the stock nginx files leave nginx's root sure.
    And STDERR should not contain "Couldn't read config/nginx/"
    And STDERR should not contain "can lead into another release"
    When I run 'cd {SITES_DIR}/bh-site-command-185.test/app/htdocs && {EE} site php-compat --php=8.4 --estimate --format=json'
    Then the command should succeed
    And the JSON field "status" in STDOUT should be "ok"
    And STDOUT should match "/"php_files":[1-9]/"
    When I run 'cd {SITES_DIR}/bh-site-command-185.test && {EE} site php-compat --php=8.4'
    Then the command should succeed
    And STDOUT should match "/^Not safe to upgrade bh-site-command-185\.test to PHP 8\.4: /"
    And STDOUT should contain "Compat Fixture 1.0 (plugin compat-fixture): 1 error"

  @wp
  Scenario: A nested --public-dir is checked from a directory inside the site
    Given the compat-scanner image is available
    And the site "bh-site-command-186.test" exists, created with "--type=wp --public-dir=/current/public/"
    And I write "<?php\n/**\n * Plugin Name: Compat Fixture\n * Version: 1.0\n */\neach( $a );\n" to the file "{SITES_DIR}/bh-site-command-186.test/app/htdocs/current/public/wp-content/plugins/compat-fixture/compat-fixture.php"
    And I make everything under "{SITES_DIR}/bh-site-command-186.test/app/htdocs/current/public/wp-content/plugins/compat-fixture" readable by everyone
    Then the "site_container_fs_path" field of site "bh-site-command-186.test" in the database should be "/var/www/htdocs/current/public"
    When I run 'cd {SITES_DIR}/bh-site-command-186.test/app/htdocs/current/public/wp-content && {EE} site php-compat --php=8.4 --format=json'
    Then the command should succeed
    And the JSON field "status" in STDOUT should be "ok"
    And the JSON field "safe_to_upgrade" in STDOUT should be "false"
    And STDERR should not contain "nginx serves"
    And STDERR should not contain "Couldn't read config/nginx/"
    # A root nginx fills in at run time below current: the record's public directory is used, with a warning.
    When I write "location /v1/ {\n    alias /var/www/htdocs/current/versions/${v}/;\n}\n" to the file "{SITES_DIR}/bh-site-command-186.test/config/nginx/custom/user.conf"
    And I run 'bin/ee site php-compat bh-site-command-186.test --php=8.4 --format=json'
    Then the command should succeed
    And the JSON field "safe_to_upgrade" in STDOUT should be "false"
    And STDERR should contain "Couldn't read config/nginx/ of bh-site-command-186.test for sure (custom/user.conf line 2), so the site record's /var/www/htdocs/current/public is taken as the directory nginx serves."
    # Into a releases/ folder, nginx may serve an old release: none is left out.
    When I write "location /v1/ {\n    alias /var/www/htdocs/releases/${v}/;\n}\n" to the file "{SITES_DIR}/bh-site-command-186.test/config/nginx/custom/user.conf"
    And I run 'bin/ee site php-compat bh-site-command-186.test --php=8.4 --format=json'
    Then the command should succeed
    And the JSON field "safe_to_upgrade" in STDOUT should be "false"
    And STDERR should contain "Couldn't read config/nginx/ of bh-site-command-186.test for sure (custom/user.conf line 2), so every release is checked."
    # A variable above current may lead nginx into any release too.
    When I write "location /v1/ {\n    alias /var/www/htdocs/versions/${v}/;\n}\n" to the file "{SITES_DIR}/bh-site-command-186.test/config/nginx/custom/user.conf"
    And I run 'bin/ee site php-compat bh-site-command-186.test --php=8.4 --format=json'
    Then the command should succeed
    And STDERR should contain "Couldn't read config/nginx/ of bh-site-command-186.test for sure (custom/user.conf line 2), so every release is checked."

  @wp
  Scenario: An nginx include of a file outside config/nginx/ checks every release
    Given the compat-scanner image is available
    And the site "bh-site-command-198.test" exists, created with "--type=wp --public-dir=current"
    # A release layout: current links to releases/2, releases/1 is an old release with an error.
    When I run 'cd {SITES_DIR}/bh-site-command-198.test/app/htdocs && mkdir releases && mv current releases/2 && cp -a releases/2 releases/1 && ln -s /var/www/htdocs/releases/2 current'
    And I write "<?php\n/**\n * Plugin Name: Compat Fixture\n * Version: 1.0\n */\neach( $a );\n" to the file "{SITES_DIR}/bh-site-command-198.test/app/htdocs/releases/1/wp-content/plugins/compat-fixture/compat-fixture.php"
    And I make everything under "{SITES_DIR}/bh-site-command-198.test/app/htdocs/releases/1/wp-content/plugins/compat-fixture" readable by everyone
    And I run 'bin/ee site php-compat bh-site-command-198.test --php=8.4 --format=json'
    Then the command should succeed
    And the JSON field "status" in STDOUT should be "ok"
    And the JSON field "errors" in STDOUT should be "0"
    And the JSON field "checked.excluded_old_releases.0" in STDOUT should be "{SITES_DIR}/bh-site-command-198.test/app/htdocs/releases/1"
    And STDERR should not contain "can lead into another release"
    # nginx reads this file from /var/www, so it may route PHP into any release.
    When I write "# routes\n" to the file "{SITES_DIR}/bh-site-command-198.test/app/site-routing.conf"
    And I write "include /var/www/site-routing.conf;\n" to the file "{SITES_DIR}/bh-site-command-198.test/config/nginx/custom/user.conf"
    And I run 'bin/ee site php-compat bh-site-command-198.test --php=8.4 --format=json'
    Then the command should succeed
    And the JSON field "status" in STDOUT should be "ok"
    And the JSON field "errors" in STDOUT should be "1"
    And the JSON field "checked.excluded_old_releases" in STDOUT should be "[]"
    And STDERR should contain "Couldn't read config/nginx/ of bh-site-command-198.test for sure (custom/user.conf line 1: a file outside config/nginx/), so every release is checked."

  Scenario: A php site whose record lost its public dir is checked with a warning
    Given the compat-scanner image is available
    And the site "bh-site-command-187.test" exists, created with "--type=php --public-dir=public"
    And I write "<?php\n$f = create_function( '', 'return 1;' );\neach( $a );\n" to the file "{SITES_DIR}/bh-site-command-187.test/app/htdocs/public/legacy.php"
    And I make everything under "{SITES_DIR}/bh-site-command-187.test/app/htdocs/public" readable by everyone
    And I set the "site_container_fs_path" field of site "bh-site-command-187.test" in the database to "/var/www/htdocs"
    When I run 'cd {SITES_DIR}/bh-site-command-187.test && {EE} site php-compat --php=8.4 --format=json'
    Then the command should succeed
    And the JSON field "status" in STDOUT should be "ok"
    And the JSON field "errors" in STDOUT should be "2"
    And STDERR should contain "but nginx serves /var/www/htdocs/public"

  @wp
  Scenario: A WP_CONTENT_DIR outside the WordPress directory is scanned, and PHP beside it too
    Given the compat-scanner image is available
    And the site "bh-site-command-188.test" exists, created with "--type=wp"
    And I write "<?php\n/**\n * Plugin Name: Compat Fixture\n */\neach( $a );\n" to the file "{SITES_DIR}/bh-site-command-188.test/app/content/plugins/compat-fixture/compat-fixture.php"
    And I write "<?php\n$f = create_function( '', 'return 1;' );\n" to the file "{SITES_DIR}/bh-site-command-188.test/app/adminer.php"
    And I make everything under "{SITES_DIR}/bh-site-command-188.test/app/content" readable by everyone
    And I make everything under "{SITES_DIR}/bh-site-command-188.test/app/adminer.php" readable by everyone
    # app/content, beside app/htdocs; defined before wp-settings.php is loaded, where WordPress reads it.
    When I run 'sed -i "s#^require_once ABSPATH#define( \"WP_CONTENT_DIR\", __DIR__ . \"/content\" );\nrequire_once ABSPATH#" {SITES_DIR}/bh-site-command-188.test/app/wp-config.php'
    Then the command should succeed
    When I run 'bin/ee site php-compat bh-site-command-188.test --php=8.4 --format=json --output={TMP}/188.json'
    Then the command should succeed
    And the JSON field "status" in STDOUT should be "ok"
    And the JSON field "safe_to_upgrade" in STDOUT should be "false"
    And the file "{TMP}/188.json" should contain ""file":"adminer.php""
    And the file "{TMP}/188.json" should contain ""file":"plugins/compat-fixture/compat-fixture.php""
    And the JSON field "checked.dir" in STDOUT should be "{SITES_DIR}/bh-site-command-188.test/app"
    And the docker container "ee-php-compat-bh-site-command-188.test" should not exist

  Scenario: Only the files nginx loads from config/nginx/ decide the root it serves
    Given the compat-scanner image is available
    And the site "bh-site-command-199.test" exists, created with "--type=php"
    And I write "<?php\neach( $a );\n" to the file "{SITES_DIR}/bh-site-command-199.test/app/htdocs/legacy.php"
    And I make everything under "{SITES_DIR}/bh-site-command-199.test/app/htdocs" readable by everyone
    # Beside the config on a real server: a script, a git checkout, old copies with another root. nginx loads none of them.
    And I write "#!/bin/sh\nfor ip in $(curl -s https://example.com/ips); do echo deny $ip; done > custom/deny.conf\n" to the file "{SITES_DIR}/bh-site-command-199.test/config/nginx/ip.sh"
    And I write "ref: refs/heads/main\n" to the file "{SITES_DIR}/bh-site-command-199.test/config/nginx/.git/HEAD"
    And I write "server {\n    root /var/www/htdocs/old;\n}\n" to the file "{SITES_DIR}/bh-site-command-199.test/config/nginx/conf.d/main.conf.prev"
    And I write "location /old/ { root /var/www/htdocs/old; }\n" to the file "{SITES_DIR}/bh-site-command-199.test/config/nginx/custom/user.conf.bak"
    And I write "location /old/ { root /var/www/htdocs/old; }\n" to the file "{SITES_DIR}/bh-site-command-199.test/config/nginx/custom/.old.conf"
    # A big geo map that main.conf does include.
    When I run 'awk "BEGIN { print \"geo \$banned {\"; for ( i = 0; i < 90000; i++ ) printf \"\t10.%d.%d.%d 1;\n\", i % 250, int( i / 250 ) % 250, i % 200; print \"}\" }" > {SITES_DIR}/bh-site-command-199.test/config/nginx/banned_geo.conf && sed -i "1i include /usr/local/openresty/nginx/conf/banned_geo.conf;" {SITES_DIR}/bh-site-command-199.test/config/nginx/conf.d/main.conf'
    Then the command should succeed
    When I note the size of the file "{EE_ROOT_DIR}/logs/ee.log"
    And I run 'bin/ee site php-compat bh-site-command-199.test --php=8.4 --format=json'
    Then the command should succeed
    And the JSON field "status" in STDOUT should be "ok"
    And the JSON field "errors" in STDOUT should be "1"
    And STDERR should be empty
    And what was appended to the file "{EE_ROOT_DIR}/logs/ee.log" since its size was noted should contain "php-compat: nginx files read: nginx.conf, mime.types, conf.d/main.conf, banned_geo.conf, "
    And what was appended to the file "{EE_ROOT_DIR}/logs/ee.log" since its size was noted should contain "custom/admin-tools.conf (EE's own, not judged)"
    And what was appended to the file "{EE_ROOT_DIR}/logs/ee.log" since its size was noted should contain "; read for sure; COMPAT_SERVED '/var/www/htdocs'."
    And what was appended to the file "{EE_ROOT_DIR}/logs/ee.log" since its size was noted should not contain "ip.sh"
    # A file nginx does load that this check can't read: the warning names it.
    When I write "#!/bin/sh\necho deny 10.0.0.1\n" to the file "{SITES_DIR}/bh-site-command-199.test/config/nginx/custom/deny.conf"
    And I run 'bin/ee site php-compat bh-site-command-199.test --php=8.4 --format=json'
    Then the command should succeed
    And the JSON field "status" in STDOUT should be "ok"
    And STDERR should contain "Couldn't read config/nginx/ of bh-site-command-199.test for sure (custom/deny.conf line 2), so every release is checked."
    # An include outside EE's own set counts too.
    When I run 'rm {SITES_DIR}/bh-site-command-199.test/config/nginx/custom/deny.conf && sed -i "1i include /usr/local/openresty/nginx/conf/extra/*.conf;" {SITES_DIR}/bh-site-command-199.test/config/nginx/conf.d/main.conf'
    Then the command should succeed
    When I write "server {\n    listen 8080;\n    root /var/www/htdocs/old;\n}\n" to the file "{SITES_DIR}/bh-site-command-199.test/config/nginx/extra/old.conf"
    And I run 'bin/ee site php-compat bh-site-command-199.test --php=8.4 --format=json'
    Then the command should succeed
    And the JSON field "status" in STDOUT should be "ok"
    And STDERR should contain "Couldn't read config/nginx/ of bh-site-command-199.test for sure (a second root at extra/old.conf line 3), so the site record's /var/www/htdocs is taken as the directory nginx serves."

  Scenario: A link in the directory of a glob include makes the read unsure and checks every release
    Given the compat-scanner image is available
    And the site "bh-site-command-200.test" exists, created with "--type=php"
    When I run 'bin/ee site php-compat bh-site-command-200.test --php=8.4 --format=json'
    Then the command should succeed
    And STDERR should be empty
    # The link resolves in the nginx container, not on this host.
    When I run 'cd {SITES_DIR}/bh-site-command-200.test/config/nginx && mv custom custom.real && ln -s /usr/local/openresty/nginx/conf/custom.real custom'
    And I run 'bin/ee site php-compat bh-site-command-200.test --php=8.4 --format=json'
    Then the command should succeed
    And the JSON field "status" in STDOUT should be "ok"
    And STDERR should match "/Couldn't read config\/nginx\/ of bh-site-command-200\.test for sure \(conf\.d\/main\.conf line \d+: a link out of config\/nginx\/\), so every release is checked\./"
    When I run 'cd {SITES_DIR}/bh-site-command-200.test/config/nginx && rm custom && mv custom.real custom'
    Then the command should succeed

  Scenario: nginx.conf as a link, dangling on this host or leading out of config/nginx/, makes the read unsure
    Given the compat-scanner image is available
    And the site "bh-site-command-200.test" exists, created with "--type=php"
    When I run 'cd {SITES_DIR}/bh-site-command-200.test/config/nginx && mv nginx.conf nginx.conf.real && ln -s /usr/local/openresty/nginx/conf/nginx.conf.real nginx.conf'
    And I run 'bin/ee site php-compat bh-site-command-200.test --php=8.4 --format=json'
    Then the command should succeed
    And STDERR should contain "Couldn't read config/nginx/ of bh-site-command-200.test for sure (nginx.conf: a link out of config/nginx/), so every release is checked."
    When I run 'cd {SITES_DIR}/bh-site-command-200.test/config/nginx && cp nginx.conf.real {SITES_DIR}/bh-site-command-200.test/nginx-shared.conf && ln -sfn {SITES_DIR}/bh-site-command-200.test/nginx-shared.conf nginx.conf'
    And I run 'bin/ee site php-compat bh-site-command-200.test --php=8.4 --format=json'
    Then the command should succeed
    And STDERR should contain "Couldn't read config/nginx/ of bh-site-command-200.test for sure (nginx.conf: a link out of config/nginx/), so every release is checked."
    When I run 'cd {SITES_DIR}/bh-site-command-200.test/config/nginx && rm nginx.conf && mv nginx.conf.real nginx.conf'
    Then the command should succeed

  Scenario: Without nginx.conf (EE's macOS layout) the read starts at main.conf, and the image's own files are no doubt
    Given the compat-scanner image is available
    And the site "bh-site-command-200.test" exists, created with "--type=php"
    # A macOS host has only main.conf and custom/: nginx reads fastcgi_params from its image.
    When I run 'cd {SITES_DIR}/bh-site-command-200.test/config/nginx && mv nginx.conf {SITES_DIR}/bh-site-command-200.test/nginx.conf.off && mv fastcgi_params {SITES_DIR}/bh-site-command-200.test/fastcgi_params.off'
    And I note the size of the file "{EE_ROOT_DIR}/logs/ee.log"
    And I run 'bin/ee site php-compat bh-site-command-200.test --php=8.4 --format=json'
    Then the command should succeed
    And STDERR should be empty
    And what was appended to the file "{EE_ROOT_DIR}/logs/ee.log" since its size was noted should contain "php-compat: nginx files read: conf.d/main.conf, custom/"
    And what was appended to the file "{EE_ROOT_DIR}/logs/ee.log" since its size was noted should contain "; read for sure; COMPAT_SERVED '/var/www/htdocs'."
    When I run 'mv {SITES_DIR}/bh-site-command-200.test/nginx.conf.off {SITES_DIR}/bh-site-command-200.test/config/nginx/nginx.conf && mv {SITES_DIR}/bh-site-command-200.test/fastcgi_params.off {SITES_DIR}/bh-site-command-200.test/config/nginx/fastcgi_params'
    Then the command should succeed

  Scenario: A .. in an include path makes the read unsure and checks every release
    Given the compat-scanner image is available
    And the site "bh-site-command-201.test" exists, created with "--type=php"
    # nginx resolves it in its container, through links and mounts this host doesn't see.
    When I run 'sed -i "1i include conf.d/../custom/*.conf;" {SITES_DIR}/bh-site-command-201.test/config/nginx/conf.d/main.conf'
    Then the command should succeed
    When I run 'bin/ee site php-compat bh-site-command-201.test --php=8.4 --format=json'
    Then the command should succeed
    And the JSON field "status" in STDOUT should be "ok"
    And STDERR should contain "Couldn't read config/nginx/ of bh-site-command-201.test for sure (conf.d/main.conf line 1: a .. or a pattern in a directory name), so every release is checked."

  Scenario: A pattern in the directory name of an include makes the read unsure and checks every release
    Given the compat-scanner image is available
    And the site "bh-site-command-202.test" exists, created with "--type=php"
    # nginx resolves it in its container, through links and mounts this host doesn't see.
    When I run 'sed -i "1i include cust*/*.conf;" {SITES_DIR}/bh-site-command-202.test/config/nginx/conf.d/main.conf'
    Then the command should succeed
    When I run 'bin/ee site php-compat bh-site-command-202.test --php=8.4 --format=json'
    Then the command should succeed
    And the JSON field "status" in STDOUT should be "ok"
    And STDERR should contain "Couldn't read config/nginx/ of bh-site-command-202.test for sure (conf.d/main.conf line 1: a .. or a pattern in a directory name), so every release is checked."

  Scenario: Unknown mounts of the nginx container make the read unsure and check every release
    Given the compat-scanner image is available
    And the site "bh-site-command-200.test" exists, created with "--type=php"
    # docker inspect of the nginx container's mounts fails.
    When I run 'mkdir -p {TMP}/bin && printf "#!/bin/sh\ncase \"\$*\" in *json\\ .Mounts*) echo injected >&2; exit 1;; esac\nexec %s \"\$@\"\n" "$(command -v docker)" > {TMP}/bin/docker && chmod 755 {TMP}/bin/docker'
    And I run 'PATH={TMP}/bin:$PATH bin/ee site php-compat bh-site-command-200.test --php=8.4 --format=json'
    Then the command should succeed
    And the JSON field "status" in STDOUT should be "ok"
    And STDERR should contain "Couldn't read config/nginx/ of bh-site-command-200.test for sure (nginx.conf: the nginx container's mounts are unknown), so every release is checked."

  Scenario: A file mounted into the directory of a glob include makes the read unsure, and the other files there are still read
    Given the compat-scanner image is available
    And the site "bh-site-command-200.test" exists, created with "--type=php"
    When I write "location /x/ { return 204; }\n" to the file "{SITES_DIR}/bh-site-command-200.test/nginx-extra/extra.conf"
    And I write "services:\n  nginx:\n    volumes:\n      - ./nginx-extra/extra.conf:/usr/local/openresty/nginx/conf/custom/extra.conf:ro\n" to the file "{SITES_DIR}/bh-site-command-200.test/user-docker-compose/nginx.yml"
    And I run 'bin/ee site enable bh-site-command-200.test --refresh --force'
    Then the command should succeed
    When I note the size of the file "{EE_ROOT_DIR}/logs/ee.log"
    And I run 'bin/ee site php-compat bh-site-command-200.test --php=8.4 --format=json'
    Then the command should succeed
    And STDERR should match "/Couldn't read config\/nginx\/ of bh-site-command-200\.test for sure \(conf\.d\/main\.conf line \d+: a mount of the nginx container over it\), so every release is checked\./"
    And what was appended to the file "{EE_ROOT_DIR}/logs/ee.log" since its size was noted should contain "custom/user.conf"

  Scenario: A stopped nginx container's mounts still count
    Given the compat-scanner image is available
    And the site "bh-site-command-200.test" exists, created with "--type=php"
    When I write "location /x/ { return 204; }\n" to the file "{SITES_DIR}/bh-site-command-200.test/nginx-extra/extra.conf"
    And I write "services:\n  nginx:\n    volumes:\n      - ./nginx-extra/extra.conf:/usr/local/openresty/nginx/conf/custom/extra.conf:ro\n" to the file "{SITES_DIR}/bh-site-command-200.test/user-docker-compose/nginx.yml"
    And I run 'bin/ee site enable bh-site-command-200.test --refresh --force'
    Then the command should succeed
    When I run 'docker stop $(docker ps -aq --filter label=io.easyengine.site=bh-site-command-200.test --filter label=com.docker.compose.service=nginx)'
    Then the command should succeed
    When I run 'bin/ee site php-compat bh-site-command-200.test --php=8.4 --format=json'
    Then the command should succeed
    And STDERR should match "/Couldn't read config\/nginx\/ of bh-site-command-200\.test for sure \(conf\.d\/main\.conf line \d+: a mount of the nginx container over it\), so every release is checked\./"
    When I run 'docker start $(docker ps -aq --filter label=io.easyengine.site=bh-site-command-200.test --filter label=com.docker.compose.service=nginx)'
    Then the command should succeed

  Scenario: A site without config/nginx/ returns at once, unsure and checking every release
    Given the compat-scanner image is available
    And the site "bh-site-command-203.test" exists, created with "--type=php"
    When I run 'mv {SITES_DIR}/bh-site-command-203.test/config/nginx {SITES_DIR}/bh-site-command-203.test/config/nginx.off'
    Then the command should succeed
    # exec: the timeout then reaches ee itself, not only the shell around it.
    When I run 'exec bin/ee site php-compat bh-site-command-203.test --php=8.4 --format=json' with a timeout of 240 seconds
    Then the command should succeed
    And the JSON field "status" in STDOUT should be "ok"
    # nginx still reads its conf directory from the site's volume, which the host no longer shows.
    And STDERR should contain "Couldn't read config/nginx/ of bh-site-command-203.test for sure (nginx.conf: a mount of the nginx container over it), so every release is checked."
    When I run 'mv {SITES_DIR}/bh-site-command-203.test/config/nginx.off {SITES_DIR}/bh-site-command-203.test/config/nginx'
    Then the command should succeed

  Scenario: In EE's macOS layout a mount over the image's nginx.conf makes the read unsure and checks every release
    Given the compat-scanner image is available
    And the site "bh-site-command-205.test" exists, created with "--type=php"
    When I run 'cp {SITES_DIR}/bh-site-command-205.test/config/nginx/nginx.conf {SITES_DIR}/bh-site-command-205.test/nginx-own.conf'
    Then the command should succeed
    When I write "services:\n  nginx:\n    volumes:\n      - ./nginx-own.conf:/usr/local/openresty/nginx/conf/nginx.conf:ro\n" to the file "{SITES_DIR}/bh-site-command-205.test/user-docker-compose/nginx.yml"
    And I run 'bin/ee site enable bh-site-command-205.test --refresh --force'
    Then the command should succeed
    # On the host only main.conf and custom/ are left, as on macOS; nginx reads the mounted nginx.conf.
    When I run 'cd {SITES_DIR}/bh-site-command-205.test/config/nginx && mv nginx.conf {SITES_DIR}/bh-site-command-205.test/nginx.conf.off && mv fastcgi_params {SITES_DIR}/bh-site-command-205.test/fastcgi_params.off'
    And I run 'bin/ee site php-compat bh-site-command-205.test --php=8.4 --format=json'
    Then the command should succeed
    And the JSON field "status" in STDOUT should be "ok"
    And STDERR should contain "Couldn't read config/nginx/ of bh-site-command-205.test for sure (nginx.conf: a mount of the nginx container over it), so every release is checked."
    When I run 'mv {SITES_DIR}/bh-site-command-205.test/nginx.conf.off {SITES_DIR}/bh-site-command-205.test/config/nginx/nginx.conf && mv {SITES_DIR}/bh-site-command-205.test/fastcgi_params.off {SITES_DIR}/bh-site-command-205.test/config/nginx/fastcgi_params'
    Then the command should succeed

  @wp
  Scenario: With nothing to check the message names the directory checked, and a release layout under htdocs is found
    Given the compat-scanner image is available
    And the site "bh-site-command-189.test" exists, created with "--type=wp"
    # Nothing at all to check: WordPress moved out of app/ altogether.
    When I run 'mkdir {SITES_DIR}/bh-site-command-189.test/off && mv {SITES_DIR}/bh-site-command-189.test/app/htdocs/* {SITES_DIR}/bh-site-command-189.test/app/wp-config.php {SITES_DIR}/bh-site-command-189.test/off/'
    And I run 'cd {SITES_DIR}/bh-site-command-189.test && {EE} site php-compat --php=8.4'
    Then the command should succeed
    And STDOUT should be exactly:
      """
      No PHP code found to check in bh-site-command-189.test. Looked for PHP in {SITES_DIR}/bh-site-command-189.test/app, except WordPress core and old releases nginx doesn't serve.
      """
    # The estimate already found nothing to check, so no check runs.
    And STDERR should contain "Estimating how long the check of bh-site-command-189.test"
    And STDERR should not contain "Checking"
    When I run 'mv {SITES_DIR}/bh-site-command-189.test/off/* {SITES_DIR}/bh-site-command-189.test/app/htdocs/ && rmdir {SITES_DIR}/bh-site-command-189.test/off && mv {SITES_DIR}/bh-site-command-189.test/app/htdocs/wp-content {SITES_DIR}/bh-site-command-189.test/app/htdocs/wp-content-off'
    # A CI/CD deploy: WordPress and its wp-config.php in releases/1, current links to it, wp-cli.yml points there, the record still says htdocs.
    When I run 'cd {SITES_DIR}/bh-site-command-189.test/app/htdocs && mkdir -p releases/1 && for f in *; do [ "$f" = releases ] || mv "$f" releases/1/; done && mv releases/1/wp-content-off releases/1/wp-content && ln -s /var/www/htdocs/releases/1 current && printf "path: current/\n" > wp-cli.yml'
    And I write "<?php\n/**\n * Plugin Name: Compat Fixture\n */\neach( $a );\n" to the file "{SITES_DIR}/bh-site-command-189.test/app/htdocs/releases/1/wp-content/plugins/compat-fixture/compat-fixture.php"
    And I make everything under "{SITES_DIR}/bh-site-command-189.test/app/htdocs/releases" readable by everyone
    And I run 'cd {SITES_DIR}/bh-site-command-189.test && {EE} site php-compat --php=8.4 --format=json'
    Then the command should succeed
    And the JSON field "status" in STDOUT should be "ok"
    And the JSON field "safe_to_upgrade" in STDOUT should be "false"

  Scenario: --estimate and --cancel take no value
    Given the site "bh-site-command-181.test" exists, created with "--type=php"
    When I run 'bin/ee site php-compat bh-site-command-181.test --php=8.4 --estimate=false'
    Then the command should fail
    And STDERR should contain "--estimate doesn't take a value."
    When I run 'bin/ee site php-compat bh-site-command-181.test --cancel=false'
    Then the command should fail
    And STDERR should contain "--cancel doesn't take a value."
    And the docker container "ee-php-compat-bh-site-command-181.test" should not exist

  Scenario: Deleting a site stops its running check and removes what php-compat kept for it
    Given the compat-scanner image is available
    And the site "bh-site-command-191.test" exists, created with "--type=php"
    And the directory "{SITES_DIR}/bh-site-command-191.test/app/htdocs/bulk" holds 5000 generated PHP files
    When I run 'bin/ee site php-compat bh-site-command-191.test --php=8.4 --estimate --format=json'
    Then the command should succeed
    When I start 'bin/ee site php-compat bh-site-command-191.test --php=8.4 --format=json' in the background
    # Paused, the scan can't finish before the delete stops it: Docker still reports a paused container as running.
    And I wait up to 120 seconds until the command "docker pause ee-php-compat-bh-site-command-191.test" succeeds
    # Lock files site-command v3.11 left behind, which delete removes too.
    And I write "" to the file "{EE_ROOT_DIR}/tmp/php-compat/.estimate-lock/bh-site-command-191.test"
    And I write "" to the file "{EE_ROOT_DIR}/tmp/php-compat/.cancel-lock/bh-site-command-191.test"
    And I run 'bin/ee site delete bh-site-command-191.test --yes'
    Then the command should succeed
    And the site "bh-site-command-191.test" should not exist
    And the docker container "ee-php-compat-bh-site-command-191.test" should not exist
    And the directory "{EE_ROOT_DIR}/tmp/php-compat/bh-site-command-191.test" should not exist
    And the file "{EE_ROOT_DIR}/tmp/php-compat/.estimate-lock/bh-site-command-191.test" should not exist
    And the file "{EE_ROOT_DIR}/tmp/php-compat/.cancel-lock/bh-site-command-191.test" should not exist
    And the file "{EE_ROOT_DIR}/tmp/php-compat/.cancel/bh-site-command-191.test" should not exist
    And the file "{EE_ROOT_DIR}/tmp/php-compat/.cancel/bh-site-command-191.test.taken" should not exist
    And STDERR should contain "Stopped the running php-compat check of bh-site-command-191.test; the delete goes on."
    When I wait up to 120 seconds for the background command to finish
    Then the JSON field "status" in STDOUT should be "cancelled"

  Scenario: A hangup doesn't stop a running check
    Given the compat-scanner image is available
    And the site "bh-site-command-183.test" exists, created with "--type=php"
    And the directory "{SITES_DIR}/bh-site-command-183.test/app/htdocs/bulk" holds 5000 generated PHP files
    When I start 'nohup bin/ee site php-compat bh-site-command-183.test --php=8.4 --format=json' in the background
    And I wait up to 120 seconds until the command "docker inspect -f '{{.State.Running}}' ee-php-compat-bh-site-command-183.test | grep -qx true" succeeds
    # [s] keeps pkill's own shell out of the match.
    And I run 'pkill -HUP -f "[s]ite php-compat bh-site-command-183.test --php=8.4 --format=json"'
    Then the command should succeed
    # A lost terminal hangs up the whole job, the docker client too.
    When I run 'pkill -HUP -f "[d]ocker run .*--name ee-php-compat-bh-site-command-183.test "'
    Then the command should succeed
    When I wait for the next second
    Then the background command should still be running
    When I wait up to 900 seconds for the background command to finish
    Then the command should succeed
    And the JSON field "status" in STDOUT should be "ok"

  @wp
  Scenario: Code mounted into the php container by a user compose file is checked too
    Given the compat-scanner image is available
    And the site "bh-site-command-190.test" exists, created with "--type=wp"
    And I write "/*\nTheme Name: Mounted Fixture\nVersion: 1.0\n*/\n" to the file "{SITES_DIR}/bh-site-command-190.test/theme-src/style.css"
    And I write "<?php\n$f = create_function( '', 'return 1;' );\n" to the file "{SITES_DIR}/bh-site-command-190.test/theme-src/functions.php"
    And I make everything under "{SITES_DIR}/bh-site-command-190.test/theme-src" readable by everyone
    And I write "services:\n  php:\n    volumes:\n      - ./theme-src:/var/www/htdocs/wp-content/themes/mounted-fixture\n" to the file "{SITES_DIR}/bh-site-command-190.test/user-docker-compose/mount.yml"
    When I run 'bin/ee site enable bh-site-command-190.test --refresh --force'
    Then the command should succeed
    When I run 'bin/ee site php-compat bh-site-command-190.test --php=8.4'
    Then the command should succeed
    And STDOUT should contain "Mounted Fixture 1.0 (theme mounted-fixture): 1 error"
    When I run 'bin/ee site disable bh-site-command-190.test'
    And I run 'bin/ee site php-compat bh-site-command-190.test --php=8.4 --format=json'
    Then the command should succeed
    And the JSON field "status" in STDOUT should be "ok"
    And the JSON field "safe_to_upgrade" in STDOUT should not be "true"
    And STDOUT should contain "{"type":"other","slug":"","branch":null,"file":"php container mounts","reason":"unreadable"}"

  @wp
  Scenario: A user compose file with env and a mount outside /var/www gets a verdict, and the mount is searched
    Given the compat-scanner image is available
    And the site "bh-site-command-194.test" exists, created with "--type=wp"
    And I write "<?php\neach( $a );\n" to the file "{SITES_DIR}/bh-site-command-194.test/shared/lib/x.php"
    And I make everything under "{SITES_DIR}/bh-site-command-194.test/shared" readable by everyone
    And I write "services:\n  php:\n    environment:\n      - TZ=Europe/Berlin\n      - WP_ENV=production\n    volumes:\n      - ./shared:/srv/shared\n      - /etc/localtime:/etc/localtime:ro\n" to the file "{SITES_DIR}/bh-site-command-194.test/user-docker-compose/extra.yml"
    When I run 'bin/ee site enable bh-site-command-194.test --refresh --force'
    Then the command should succeed
    When I run 'bin/ee site php-compat bh-site-command-194.test --php=8.4 --format=json'
    Then the command should succeed
    And the JSON field "status" in STDOUT should be "ok"
    And the JSON field "safe_to_upgrade" in STDOUT should be "false"
    And STDOUT should not contain "/etc/localtime"
    When I run 'bin/ee site php-compat bh-site-command-194.test --php=8.4'
    Then the command should succeed
    And STDOUT should contain "/srv/shared"
    And STDOUT should contain "    PHPCompatibility.FunctionUse.RemovedFunctions.eachDeprecatedRemoved"

  @wp
  Scenario: PHP config, extra groups and another group a user compose file gives the php container make the verdict "can't confirm"
    Given the compat-scanner image is available
    And the site "bh-site-command-196.test" exists, created with "--type=wp"
    # The site's own php/ config copied, plus a prepend in its conf.d, mounted over /usr/local/etc/php: PHP reads that conf.d.
    When I run 'cd {SITES_DIR}/bh-site-command-196.test && cp -a config/php/php php-own && printf "auto_prepend_file = /usr/local/etc/php/prepend.php\n" > php-own/conf.d/zz-prepend.ini && printf "<?php\n" > php-own/prepend.php && chmod -R a+rX php-own'
    Then the command should succeed
    And I write "services:\n  php:\n    volumes:\n      - ./php-own:/usr/local/etc/php\n" to the file "{SITES_DIR}/bh-site-command-196.test/user-docker-compose/php.yml"
    When I run 'bin/ee site enable bh-site-command-196.test --refresh --force'
    Then the command should succeed
    When I run 'bin/ee site php-compat bh-site-command-196.test --php=8.4'
    Then the command should succeed
    And STDOUT should contain "Can't confirm bh-site-command-196.test is safe for PHP 8.4"
    And STDOUT should contain "/usr/local/etc/php/prepend.php"
    When I run 'rm {SITES_DIR}/bh-site-command-196.test/user-docker-compose/php.yml'
    And I write "services:\n  php:\n    group_add:\n      - 4242\n" to the file "{SITES_DIR}/bh-site-command-196.test/user-docker-compose/groups.yml"
    And I run 'bin/ee site enable bh-site-command-196.test --refresh --force'
    Then the command should succeed
    When I run 'bin/ee site php-compat bh-site-command-196.test --php=8.4 --format=json'
    Then the command should succeed
    And the JSON field "status" in STDOUT should be "ok"
    And the JSON field "safe_to_upgrade" in STDOUT should not be "true"
    And STDOUT should contain "{"type":"other","slug":"","branch":null,"file":"php container groups","reason":"unreadable"}"
    When I run 'rm {SITES_DIR}/bh-site-command-196.test/user-docker-compose/groups.yml'
    And I write "services:\n  php:\n    user: 'www-data:4242'\n" to the file "{SITES_DIR}/bh-site-command-196.test/user-docker-compose/user.yml"
    And I run 'bin/ee site enable bh-site-command-196.test --refresh --force'
    Then the command should succeed
    When I run 'bin/ee site php-compat bh-site-command-196.test --php=8.4 --format=json'
    Then the command should succeed
    And the JSON field "safe_to_upgrade" in STDOUT should not be "true"
    And STDOUT should contain "{"type":"other","slug":"","branch":null,"file":"php container groups","reason":"unreadable"}"

  @wp
  Scenario: WordPress in its own directory is found through the index.php nginx serves
    Given the compat-scanner image is available
    And the site "bh-site-command-192.test" exists, created with "--type=wp"
    # Core and wp-content in htdocs/wp, loaded by htdocs/index.php; wp-config.php one level up, where WordPress looks; no wp-cli.yml.
    When I run 'cd {SITES_DIR}/bh-site-command-192.test/app/htdocs && mkdir wp && mv wp-admin wp-includes wp-content wp-*.php index.php license.txt readme.html xmlrpc.php wp/ && mv ../wp-config.php ./ && printf "<?php\ndefine( \"WP_USE_THEMES\", true );\nrequire __DIR__ . \"/wp/wp-blog-header.php\";\n" > index.php && chown -R 33:33 .'
    Then the command should succeed
    And I write "<?php\n/**\n * Plugin Name: Compat Fixture\n * Version: 1.0\n */\neach( $a );\n" to the file "{SITES_DIR}/bh-site-command-192.test/app/htdocs/wp/wp-content/plugins/compat-fixture/compat-fixture.php"
    And I make everything under "{SITES_DIR}/bh-site-command-192.test/app/htdocs/wp/wp-content/plugins/compat-fixture" readable by everyone
    When I run 'cd {SITES_DIR}/bh-site-command-192.test && {EE} site php-compat --php=8.4 --format=json'
    Then the command should succeed
    And the JSON field "status" in STDOUT should be "ok"
    And the JSON field "safe_to_upgrade" in STDOUT should be "false"
    # An index.php that names WordPress through a variable: the install is found by the scanner all the same.
    When I run 'printf "<?php\n\$d = __DIR__ . \"/wp\";\nrequire \$d . \"/wp-blog-header.php\";\n" > {SITES_DIR}/bh-site-command-192.test/app/htdocs/index.php && printf "<?php\neach( \$a );\n" > {SITES_DIR}/bh-site-command-192.test/app/htdocs/tool.php && chmod 0644 {SITES_DIR}/bh-site-command-192.test/app/htdocs/tool.php'
    And I run 'bin/ee site php-compat bh-site-command-192.test --php=8.4 --format=json'
    Then the command should succeed
    And the JSON field "status" in STDOUT should be "ok"
    And the JSON field "safe_to_upgrade" in STDOUT should be "false"
    And STDOUT should match "/"errors":[2-9]/"

  Scenario: An html site is refused
    Given the html site "bh-site-command-182.test" exists
    When I run 'bin/ee site php-compat bh-site-command-182.test --php=8.4'
    Then the command should fail
    And STDERR should contain "ee site php-compat supports wp and php sites; bh-site-command-182.test is a html site."
    And the directory "{EE_ROOT_DIR}/tmp/php-compat/bh-site-command-182.test" should not exist
    And the docker container "ee-php-compat-bh-site-command-182.test" should not exist

  # 9.9 fails in the dispatcher; 8 passes its loose comparison (8 == 8.0) and is caught by the command. PHP 7.4 also passes 8.4- through loosely.
  Scenario Outline: A bad --php value, a missing one, or a flag --cancel does not take is rejected
    Given the site "bh-site-command-181.test" exists, created with "--type=php"
    When I run 'bin/ee site php-compat bh-site-command-181.test <flags>'
    Then the command should fail
    And STDERR should contain "<message>"
    And the docker container "ee-php-compat-bh-site-command-181.test" should not exist

    Examples:
      | flags                | message                                   |
      | --php=9.9            | Invalid value specified for 'php'         |
      | --php=8              | Invalid --php value. Use one of: 5.6, 7.0 |
      | --php=8.4-           | Invalid                                   |
      | --php=abc            | Invalid value specified for 'php'         |
      |                      | missing --php parameter                   |
      | --estimate           | missing --php parameter                   |
      | --cancel --php=8.4   | --php doesn't apply to --cancel.          |
      | --cancel --estimate  | --estimate doesn't apply to --cancel.     |
      | --cancel --timeout=5 | --timeout doesn't apply to --cancel.      |

  # The 5,000 generated files (about 30 MB) keep the first scan running for tens of seconds, well past the second command.
  Scenario: A second check while one of the same site runs reports busy
    Given the compat-scanner image is available
    And the site "bh-site-command-183.test" exists, created with "--type=php"
    And the directory "{SITES_DIR}/bh-site-command-183.test/app/htdocs/bulk" holds 5000 generated PHP files
    When I start 'bin/ee site php-compat bh-site-command-183.test --php=8.4 --format=json' in the background
    And I wait up to 120 seconds until the command "docker inspect -f '{{.State.Running}}' ee-php-compat-bh-site-command-183.test | grep -qx true" succeeds
    And I run 'bin/ee site php-compat bh-site-command-183.test --php=8.4 --format=json'
    Then the command should succeed
    And STDOUT should be exactly:
      """
      {"v":1,"status":"busy","site":"bh-site-command-183.test","target":"8.4","safe_to_upgrade":null}
      """
    When I run 'bin/ee site php-compat bh-site-command-183.test --php=8.4'
    Then the command should succeed
    And STDOUT should be exactly:
      """
      A check or an estimate of bh-site-command-183.test is already running.
      """
    When I wait up to 900 seconds for the background command to finish
    Then the command should succeed
    And the JSON field "status" in STDOUT should be "ok"
    And the directory "{EE_ROOT_DIR}/tmp/php-compat/bh-site-command-183.test" should not exist
    And the docker container "ee-php-compat-bh-site-command-183.test" should not exist

  Scenario: An estimate while a check of the same site runs is busy, and --cancel stops that check
    Given the compat-scanner image is available
    And the site "bh-site-command-183.test" exists, created with "--type=php"
    And the directory "{SITES_DIR}/bh-site-command-183.test/app/htdocs/bulk" holds 5000 generated PHP files
    When I start 'bin/ee site php-compat bh-site-command-183.test --php=8.4 --format=json' in the background
    And I wait up to 120 seconds until the command "docker inspect -f '{{.State.Running}}' ee-php-compat-bh-site-command-183.test | grep -qx true" succeeds
    And I run 'bin/ee site php-compat bh-site-command-183.test --php=8.4 --estimate --format=json'
    Then the command should succeed
    And STDOUT should be exactly:
      """
      {"v":1,"status":"busy","estimate":true,"site":"bh-site-command-183.test","target":"8.4","safe_to_upgrade":null}
      """
    And the background command should still be running
    When I run 'bin/ee site php-compat bh-site-command-183.test --cancel --format=json'
    Then the command should succeed
    And STDOUT should be exactly:
      """
      {"v":1,"status":"cancelled","cancel":true,"site":"bh-site-command-183.test"}
      """
    When I wait up to 120 seconds for the background command to finish
    Then the command should succeed
    And the JSON field "status" in STDOUT should be "cancelled"
    And the directory "{EE_ROOT_DIR}/tmp/php-compat/bh-site-command-183.test" should not exist
    And the docker container "ee-php-compat-bh-site-command-183.test" should not exist

  # Paused, the estimate a table check runs first can't end before the step after it.
  Scenario: A table check whose estimate fails says so and checks anyway
    Given the compat-scanner image is available
    And the site "bh-site-command-184.test" exists, created with "--type=php"
    And the directory "{SITES_DIR}/bh-site-command-184.test/app/htdocs/bulk" holds 5000 generated PHP files
    When I start 'bin/ee site php-compat bh-site-command-184.test --php=8.4' in the background
    And I wait up to 120 seconds until the command "docker pause $(docker ps -q --filter label=ee-php-compat-estimate-site=bh-site-command-184.test)" succeeds
    And I run 'docker rm -f $(docker ps -aq --filter label=ee-php-compat-estimate-site=bh-site-command-184.test)'
    Then the command should succeed
    When I wait up to 900 seconds for the background command to finish
    Then the command should succeed
    And STDERR should match "/Estimating how long the check of bh-site-command-184\.test for PHP 8\.4 will take\. [^\n]+\nCouldn't estimate how long it will take \(the scanner [^\n]+\); checking anyway\.\nChecking bh-site-command-184\.test for PHP 8\.4\. [^\n]+\n/"
    And STDOUT should match "/^(No PHP 8\.4|Can't confirm|Not safe) /"
    And the directory "{EE_ROOT_DIR}/tmp/php-compat/bh-site-command-184.test" should not exist
    And the docker container "ee-php-compat-bh-site-command-184.test" should not exist

  # Paused, the estimate never answers: the client gives up after ESTIMATE_TIMEOUT plus the process margin (3 minutes).
  Scenario: A table check whose estimate times out removes the estimate container, then checks
    Given the compat-scanner image is available
    And the site "bh-site-command-184.test" exists, created with "--type=php"
    And the directory "{SITES_DIR}/bh-site-command-184.test/app/htdocs/bulk" holds 5000 generated PHP files
    When I start 'bin/ee site php-compat bh-site-command-184.test --php=8.4' in the background
    And I wait up to 120 seconds until the command "docker pause $(docker ps -q --filter label=ee-php-compat-estimate-site=bh-site-command-184.test)" succeeds
    And I wait up to 300 seconds until the command "docker inspect -f '{{.State.Running}}' ee-php-compat-bh-site-command-184.test | grep -qx true" succeeds
    # The check runs alone: the timed-out estimate is gone before it starts.
    And I run 'docker ps -aq --filter label=ee-php-compat-estimate-site=bh-site-command-184.test'
    Then STDOUT should be empty
    When I wait up to 900 seconds for the background command to finish
    Then the command should succeed
    And STDERR should match "/Estimating how long the check of bh-site-command-184\.test for PHP 8\.4 will take\. [^\n]+\nCouldn't estimate how long it will take \(timed out after 120 s\); checking anyway\.\nChecking bh-site-command-184\.test for PHP 8\.4\. [^\n]+\n/"
    And STDOUT should match "/^(No PHP 8\.4|Can't confirm|Not safe) /"
    And the docker container "ee-php-compat-bh-site-command-184.test" should not exist

  Scenario: Deleting a site during the estimate a table check runs first stops the check
    Given the compat-scanner image is available
    And the site "bh-site-command-191.test" exists, created with "--type=php"
    And the directory "{SITES_DIR}/bh-site-command-191.test/app/htdocs/bulk" holds 5000 generated PHP files
    When I start 'bin/ee site php-compat bh-site-command-191.test --php=8.4' in the background
    And I wait up to 120 seconds until the command "docker pause $(docker ps -q --filter label=ee-php-compat-estimate-site=bh-site-command-191.test)" succeeds
    And I run 'bin/ee site delete bh-site-command-191.test --yes'
    Then the command should succeed
    And the site "bh-site-command-191.test" should not exist
    When I run 'docker ps -aq --filter label=ee-php-compat-estimate-site=bh-site-command-191.test'
    Then STDOUT should be empty
    When I wait up to 120 seconds for the background command to finish
    Then the command should succeed
    And STDOUT should be exactly:
      """
      The check of bh-site-command-191.test for PHP 8.4 was cancelled.
      """
    And STDERR should contain "Estimating how long the check of bh-site-command-191.test for PHP 8.4 will take."
    And STDERR should not contain "Checking"
    And the docker container "ee-php-compat-bh-site-command-191.test" should not exist
    And the directory "{EE_ROOT_DIR}/tmp/php-compat/bh-site-command-191.test" should not exist

  Scenario: --cancel during the estimate a table check runs first stops the check
    Given the compat-scanner image is available
    And the site "bh-site-command-183.test" exists, created with "--type=php"
    And the directory "{SITES_DIR}/bh-site-command-183.test/app/htdocs/bulk" holds 5000 generated PHP files
    When I start 'bin/ee site php-compat bh-site-command-183.test --php=8.4' in the background
    And I wait up to 120 seconds until the command "docker pause $(docker ps -q --filter label=ee-php-compat-estimate-site=bh-site-command-183.test)" succeeds
    # The estimate runs under the check's site lock: a second check is busy before it prints anything.
    And I run 'bin/ee site php-compat bh-site-command-183.test --php=8.4'
    Then the command should succeed
    And STDOUT should be exactly:
      """
      A check or an estimate of bh-site-command-183.test is already running.
      """
    And STDERR should not contain "Estimating"
    When I run 'bin/ee site php-compat bh-site-command-183.test --cancel'
    Then the command should succeed
    And STDOUT should be exactly:
      """
      Cancelled the check of bh-site-command-183.test.
      """
    When I wait up to 120 seconds for the background command to finish
    Then the command should succeed
    And STDOUT should be exactly:
      """
      The check of bh-site-command-183.test for PHP 8.4 was cancelled.
      """
    And STDERR should contain "Estimating how long the check of bh-site-command-183.test for PHP 8.4 will take."
    And STDERR should not contain "Checking"
    When I run 'docker ps -aq --filter label=ee-php-compat-estimate-site=bh-site-command-183.test'
    Then STDOUT should be empty
    And the docker container "ee-php-compat-bh-site-command-183.test" should not exist

  Scenario: On a terminal a table check shows the time elapsed, and clears that line before the result
    Given the compat-scanner image is available
    And the site "bh-site-command-183.test" exists, created with "--type=php"
    And the directory "{SITES_DIR}/bh-site-command-183.test/app/htdocs/bulk" holds 5000 generated PHP files
    When I run 'script -qec "bin/ee site php-compat bh-site-command-183.test --php=8.4" /dev/null > {TMP}/tty.out'
    Then the command should succeed
    # cat -v keeps the escape sequences, which the STDOUT steps strip.
    When I run 'cat -v {TMP}/tty.out'
    And STDOUT should match "/\^MChecking: \d+s elapsed of about \d+ (seconds?|minutes?) \(\d+ to \d+\)\^\[\[K/"
    And STDOUT should match "/\^\[\[K\^M\^\[\[K(\^M)?\n(No PHP 8\.4|Can't confirm|Not safe) /"

  Scenario: No temporary directory or container is left behind, also when the check times out
    Given the compat-scanner image is available
    And the site "bh-site-command-183.test" exists, created with "--type=php"
    And the directory "{SITES_DIR}/bh-site-command-183.test/app/htdocs/bulk" holds 5000 generated PHP files
    When I run 'bin/ee site php-compat bh-site-command-183.test --php=8.4 --format=json --timeout=1'
    Then the command should succeed
    And the JSON field "status" in STDOUT should be "tool_error"
    And the JSON field "safe_to_upgrade" in STDOUT should be null
    And the JSON field "detail" in STDOUT should contain "timed out after 1 s"
    And the directory "{EE_ROOT_DIR}/tmp/php-compat/bh-site-command-183.test" should not exist
    And the docker container "ee-php-compat-bh-site-command-183.test" should not exist
    # In the table format the estimate runs first and doesn't count against --timeout.
    When I run 'bin/ee site php-compat bh-site-command-183.test --php=8.4 --timeout=1'
    Then the command should succeed
    And STDERR should match "/It should take about [^\n]+\nChecking bh-site-command-183\.test for PHP 8\.4\. /"
    And STDOUT should match "/^The check of bh-site-command-183\.test for PHP 8\.4 didn't finish: timed out after 1 s/"
    And the directory "{EE_ROOT_DIR}/tmp/php-compat/bh-site-command-183.test" should not exist
    And the docker container "ee-php-compat-bh-site-command-183.test" should not exist

  Scenario: A leftover of a killed check is removed by the next check
    Given the compat-scanner image is available
    And the site "bh-site-command-184.test" exists, created with "--type=php"
    And I write "<?php\nfunction bh_compat_ok() { return 1; }\n" to the file "{SITES_DIR}/bh-site-command-184.test/app/htdocs/clean/ok.php"
    And I make everything under "{SITES_DIR}/bh-site-command-184.test/app/htdocs/clean" readable by everyone
    And a killed php-compat scan of site "bh-site-command-184.test" left its temporary directory and container behind
    And the directory "{EE_ROOT_DIR}/tmp/php-compat/bh-site-command-184.test" should exist
    And the docker container "ee-php-compat-bh-site-command-184.test" should exist
    When I run 'bin/ee site php-compat bh-site-command-184.test --php=8.4 --format=json'
    Then the command should succeed
    And the JSON field "status" in STDOUT should be "ok"
    And the JSON field "safe_to_upgrade" in STDOUT should be "true"
    And the directory "{EE_ROOT_DIR}/tmp/php-compat/bh-site-command-184.test" should not exist
    And the docker container "ee-php-compat-bh-site-command-184.test" should not exist

  Scenario: --cancel with nothing running says so
    Given the site "bh-site-command-184.test" exists, created with "--type=php"
    When I run 'bin/ee site php-compat bh-site-command-184.test --cancel --format=json'
    Then the command should succeed
    And STDOUT should be exactly:
      """
      {"v":1,"status":"not_running","cancel":true,"site":"bh-site-command-184.test"}
      """
    When I run 'bin/ee site php-compat bh-site-command-184.test --cancel'
    Then the command should succeed
    And STDOUT should be exactly:
      """
      No check of bh-site-command-184.test is running.
      """
    And the docker container "ee-php-compat-bh-site-command-184.test" should not exist

  # Deterministic: a scan killed before its cleanup stands in for a running one (the race with a live scan is unit- and live-tested).
  Scenario: --cancel stops the container of a check and removes its temporary directory
    Given the compat-scanner image is available
    And the site "bh-site-command-184.test" exists, created with "--type=php"
    And I write "<?php\nfunction bh_compat_ok() { return 1; }\n" to the file "{SITES_DIR}/bh-site-command-184.test/app/htdocs/clean/ok.php"
    And I make everything under "{SITES_DIR}/bh-site-command-184.test/app/htdocs/clean" readable by everyone
    And a killed php-compat scan of site "bh-site-command-184.test" left its temporary directory and a running container behind
    And the docker container "ee-php-compat-bh-site-command-184.test" should be running
    When I run 'bin/ee site php-compat bh-site-command-184.test --cancel --format=json'
    Then the command should succeed
    And STDOUT should be exactly:
      """
      {"v":1,"status":"cancelled","cancel":true,"site":"bh-site-command-184.test"}
      """
    And the docker container "ee-php-compat-bh-site-command-184.test" should not exist
    And the directory "{EE_ROOT_DIR}/tmp/php-compat/bh-site-command-184.test" should not exist
    And the file "{EE_ROOT_DIR}/tmp/php-compat/.cancel/bh-site-command-184.test" should not exist
    When I run 'bin/ee site php-compat bh-site-command-184.test --cancel'
    Then the command should succeed
    And STDOUT should be exactly:
      """
      No check of bh-site-command-184.test is running.
      """
    # The next check runs normally: no cancel request is left behind.
    When I run 'bin/ee site php-compat bh-site-command-184.test --php=8.4 --format=json'
    Then the command should succeed
    And the JSON field "status" in STDOUT should be "ok"
    And the JSON field "safe_to_upgrade" in STDOUT should be "true"

  Scenario: --cancel removes the stopped container and directory of a killed check
    Given the compat-scanner image is available
    And the site "bh-site-command-184.test" exists, created with "--type=php"
    And a killed php-compat scan of site "bh-site-command-184.test" left its temporary directory and container behind
    When I run 'bin/ee site php-compat bh-site-command-184.test --cancel'
    Then the command should succeed
    And STDOUT should be exactly:
      """
      No check of bh-site-command-184.test is running.
      """
    And the docker container "ee-php-compat-bh-site-command-184.test" should not exist
    And the directory "{EE_ROOT_DIR}/tmp/php-compat/bh-site-command-184.test" should not exist

  Scenario: --cancel of a site that doesn't exist is refused
    When I run 'bin/ee site php-compat bh-site-command-missing.test --cancel'
    Then the command should fail
    And STDERR should contain "Could not find the site you wish to run site php-compat command on."
