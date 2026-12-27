<?php

// Table/column checks (SHOW COLUMNS, CREATE TABLE IF NOT EXISTS, ...) only need to run once:
// after that the schema is in place. schema_once('name') returns true the first time a check
// runs in this login session and false afterwards, so the check can be skipped.
// Changing any file in includes/ (a deploy) starts the checks again.
function schema_once($name)
{
    static $ran = [];
    static $version = null;

    if(isset($ran[$name])){
        return false;
    }

    $ran[$name] = true;

    if(session_status() !== PHP_SESSION_ACTIVE){
        return true;
    }

    if($version === null){
        $stamp = '';
        foreach(glob(__DIR__ . '/*.php') ?: [] as $file){
            $stamp .= basename($file) . filemtime($file) . ';';
        }
        $version = md5($stamp . ($GLOBALS['db'] ?? ''));
    }

    if(($_SESSION['__schema_version'] ?? '') !== $version){
        $_SESSION['__schema_version'] = $version;
        $_SESSION['__schema_done'] = [];
    }

    if(!empty($_SESSION['__schema_done'][$name])){
        return false;
    }

    $_SESSION['__schema_done'][$name] = 1;

    return true;
}

// Keep a value found by a check (e.g. which tables exist) for as long as the check is skipped.
function schema_remember($name, $value)
{
    if(session_status() === PHP_SESSION_ACTIVE){
        $_SESSION['__schema_done']['data:' . $name] = $value;
    }
}

// The value kept by schema_remember(), or null when the check has to run again.
function schema_recall($name)
{
    return session_status() === PHP_SESSION_ACTIVE ? ($_SESSION['__schema_done']['data:' . $name] ?? null) : null;
}

// After an import or data reset the tables may be rebuilt, so every check runs again.
function schema_cache_reset()
{
    if(session_status() === PHP_SESSION_ACTIVE){
        unset($_SESSION['__schema_done'], $_SESSION['__schema_version']);
    }
}

// A one-time data step for the whole database (e.g. keeping each company's choice when an option
// moves to Super Admin). True only the very first time $name is asked for; asked once per session.
function app_run_once($conn, $name)
{
    if(!schema_once('app_run_once:' . $name)) return false;
    static $table = false;
    if(!$table){
        mysqli_query($conn, 'CREATE TABLE IF NOT EXISTS app_run_once (name VARCHAR(100) NOT NULL PRIMARY KEY, done_at DATETIME NOT NULL)');
        $table = true;
    }
    $stmt = mysqli_prepare($conn, 'INSERT IGNORE INTO app_run_once (name, done_at) VALUES (?, NOW())');
    mysqli_stmt_bind_param($stmt, 's', $name);
    mysqli_stmt_execute($stmt);
    return mysqli_stmt_affected_rows($stmt) === 1;
}
