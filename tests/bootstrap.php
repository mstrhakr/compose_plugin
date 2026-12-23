<?php

/**
 * Compose Manager Plugin - Test Bootstrap
 *
 * Uses the plugin-tests framework to set up the test environment.
 * This is a minimal bootstrap that delegates to the framework.
 */

declare(strict_types=1);

// Stub the logger function before source files are loaded.
// On Linux this is a syslog command; on Windows it doesn't exist.
if (!function_exists('logger')) {
    function logger(string $message = ''): void
    {
        // no-op in test environment
    }
}

// Stub composeLogger before source files are loaded.
// It calls exec("logger ...") internally which doesn't exist on Windows.
// The messages are kept in $GLOBALS['composeLoggerMessages'], so a test can
// see what was logged (the command a ttyd action would have run, for one).
if (!function_exists('composeLogger')) {
    function composeLogger($message, $data = null, $type = 'daemon', $level = 'info'): void
    {
        $GLOBALS['composeLoggerMessages'][] = (string) $message;
    }
}

// Pre-define /boot and /var/lib/docker constants before Defines.php is loaded
// so they resolve to writable temp paths on CI where /boot does not exist.
$_bootConfigTemp = sys_get_temp_dir() . '/compose_manager_boot_config';
if (!is_dir($_bootConfigTemp)) {
    mkdir($_bootConfigTemp, 0755, true);
}
define('COMPOSE_UPDATE_STATUS_FILE', $_bootConfigTemp . '/update-status.json');
define('COMPOSE_CONTAINER_CACHE_FILE', $_bootConfigTemp . '/containers.cache.json');
define('COMPOSE_STACK_ORDER_FILE',   $_bootConfigTemp . '/stack-order.json');
define('COMPOSE_LEGACY_ORIGIN_FILE', $_bootConfigTemp . '/legacy-origin');
define('UNRAID_UPDATE_STATUS_FILE',  sys_get_temp_dir() . '/unraid-update-status.json');
define('PENDING_RECHECK_FILE',       $_bootConfigTemp . '/pending-recheck.json');
define('COMPOSE_TTYD_SOCKET_DIR',    sys_get_temp_dir());
defined('COMPOSE_SKIP_TTYD_EXEC') || define('COMPOSE_SKIP_TTYD_EXEC', true);
define('COMPOSE_ICON_CACHE_DIR',     sys_get_temp_dir() . '/compose_manager_icon_cache_test');
define('COMPOSE_DM_ICON_RAM_DIR',     sys_get_temp_dir() . '/compose_manager_dm_images_ram');
define('COMPOSE_DM_ICON_PERSIST_DIR', sys_get_temp_dir() . '/compose_manager_dm_images');
define('COMPOSE_DM_WEBUI_INFO_FILE',  sys_get_temp_dir() . '/compose_manager_dm_docker.json');
define('COMPOSE_CREDENTIAL_VAULT_FILE', sys_get_temp_dir() . '/compose_manager_credentials.vault');
define('COMPOSE_CREDENTIAL_KEY_FILE', sys_get_temp_dir() . '/compose_manager_credentials.key');
define('COMPOSE_DOCKER_CONFIG_DIR', sys_get_temp_dir() . '/compose_manager_docker_configs');
define('COMPOSE_GITHUB_DEVICE_DIR', sys_get_temp_dir() . '/compose_manager_github_device');
// Git-backed stack tests fake Unraid's /mnt, array state and mount table in temp files.
define('COMPOSE_GIT_MNT_DIR', sys_get_temp_dir() . '/compose_git_mnt');
define('COMPOSE_GIT_DEFAULT_CLONES_ROOT', COMPOSE_GIT_MNT_DIR . '/user/appdata/compose.manager/git');
define('COMPOSE_UNRAID_VAR_INI', sys_get_temp_dir() . '/compose_git_var.ini');
define('COMPOSE_MOUNTS_FILE', sys_get_temp_dir() . '/compose_git_mounts');
define('COMPOSE_GIT_HOME_DIR', sys_get_temp_dir() . '/compose_git_home');
define('COMPOSE_GIT_CREDENTIAL_DIR', sys_get_temp_dir() . '/compose_git_credentials');
// A scripted stand-in for the docker CLI (see FakeDocker in the git deploy tests).
define('COMPOSE_DOCKER_BIN', sys_get_temp_dir() . '/compose_fake_docker/docker');
define('COMPOSE_LOCK_DIR', sys_get_temp_dir() . '/compose_manager_locks');
define('COMPOSE_UI_OPERATION_DIR', sys_get_temp_dir() . '/compose-manager-ui-operations');
// Point to the dev-env resvg binary when present; plugin path used on real Unraid
define('COMPOSE_RESVG_BIN',          is_executable('/tmp/resvg') ? '/tmp/resvg'
    : '/usr/local/emhttp/plugins/compose.manager/bin/resvg');
unset($_bootConfigTemp);

// Load the plugin-tests framework
require_once __DIR__ . '/framework/src/php/bootstrap.php';

use PluginTests\PluginBootstrap;
use PluginTests\StreamWrapper\UnraidStreamWrapper;
use PluginTests\Mocks\FunctionMocks;

// Initialize the plugin test environment
// This auto-maps all .php files from source/compose.manager/include/ to Unraid paths
PluginBootstrap::init(
    'compose.manager',
    __DIR__ . '/../source/compose.manager/include',
    [
        'config' => [
            'PROJECTS_FOLDER' => sys_get_temp_dir() . '/compose_test_projects',
            'DEBUG_TO_LOG' => 'false',
        ],
        'subPath' => 'include',
    ]
);

// Map compose.manager writable support paths to a temp-backed plugin root.
// The framework auto-maps PHP source files under include/, but tests that
// create helper scripts or cron files under plugin_root need explicit file
// mappings in CI where /usr/local/emhttp/... does not exist on disk.
$pluginTempRoot = sys_get_temp_dir() . '/compose_manager_plugin_testfs';
$pluginTempScripts = $pluginTempRoot . '/scripts';
$pluginTempPhp = $pluginTempRoot . '/php';

foreach ([$pluginTempRoot, $pluginTempScripts, $pluginTempPhp] as $dir) {
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
}

UnraidStreamWrapper::addMappings([
    '/usr/local/emhttp/plugins/compose.manager' => $pluginTempRoot,
    '/usr/local/emhttp/plugins/compose.manager/scripts' => $pluginTempScripts,
    '/usr/local/emhttp/plugins/compose.manager/php' => $pluginTempPhp,
    '/usr/local/emhttp/plugins/compose.manager/autoupdate.json' => $pluginTempRoot . '/autoupdate.json',
    '/usr/local/emhttp/plugins/compose.manager/compose_manager_autoupdate' => $pluginTempRoot . '/compose_manager_autoupdate',
    '/usr/local/emhttp/plugins/compose.manager/scripts/compose_autoupdate.sh' => $pluginTempScripts . '/compose_autoupdate.sh',
    '/usr/local/emhttp/plugins/compose.manager/php/sh_wrapper.php' => $pluginTempPhp . '/sh_wrapper.php',
]);

// Set up test compose projects directory
$testComposeRoot = sys_get_temp_dir() . '/compose_test_projects';
if (!is_dir($testComposeRoot)) {
    mkdir($testComposeRoot, 0755, true);
}

// Set compose_root global (used by plugin)
$GLOBALS['compose_root'] = $testComposeRoot;

// Legacy project-identity migration must never shell out to the host's Docker
// during tests. Default to "Docker reachable, no compose resources"; individual
// tests override this with ProjectIdentity::setProbe().
require_once '/usr/local/emhttp/plugins/compose.manager/include/ProjectIdentity.php';
ProjectIdentity::setProbe(static fn(): array => []);
