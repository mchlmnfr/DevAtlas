<?php
/** Offline Central DB Studio; PostgreSQL is the only database used by this module. */
require_once __DIR__.'/../config/Database.php';
foreach (['Definition','SnapshotImporter','SqlGenerator','Integration','Reconciler','Studio'] as $class) require_once __DIR__.'/CentralDbStudio/'.$class.'.php';
