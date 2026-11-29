<?php

use Flarum\Testing\integration\Setup\SetupScript;

require __DIR__.'/../../vendor/autoload.php';

$setup = new SetupScript();

$setup->run();

/*
 * Stand-in tables for the optional extensions IntegrationsTest fakes. They
 * are created here, once, because DDL inside a test would commit MySQL's
 * per-test transaction and leak rows into the next test.
 */
$config = require $setup->tmpDir().'/config.php';
$database = $config['database'];
// SQLite's file sits in the test tmp dir under a relative name. Core resolves
// it against its Paths; there is no forum container here, so do the same by
// hand (Flarum 2.1's Illuminate otherwise asks the container for Paths).
if ($database['driver'] === 'sqlite' && ! file_exists($database['database'])) {
    $database['database'] = $setup->tmpDir().'/'.$database['database'];
}
$capsule = new Illuminate\Database\Capsule\Manager();
$capsule->addConnection($database);
$schema = $capsule->getConnection()->getSchemaBuilder();

// ernestdefoe/brainstorm 1.2
if (! $schema->hasTable('quizzes')) {
    $schema->create('quizzes', function (Illuminate\Database\Schema\Blueprint $table) {
        $table->increments('id');
        $table->string('title');
        $table->string('slug');
        $table->boolean('leaderboard');
    });
}
if (! $schema->hasTable('quiz_leaderboard_opt_outs')) {
    $schema->create('quiz_leaderboard_opt_outs', fn (Illuminate\Database\Schema\Blueprint $table) => $table->unsignedInteger('user_id')->primary());
}
