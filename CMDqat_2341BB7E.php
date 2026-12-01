<?php // CMDqat ————————————————————————————————————————————————————————————————————————————————— 2341BB7E@20261201:6.16
// CMDqat v6.16 - PHP CLI / SQLite3 / task Windows on-demand.
// Comandi accodati Windows: IDLE_PRIORITY_CLASS dalla creazione del processo.
// FILE: cron indipendente, READY confermato al primo minuto utile dopo >=60 s.
// --z elimina solo job terminali; --f ricrea lo schema solo dopo conferma.

declare(strict_types=1);

const cqVersion = 10; // schema SQLite v10: monitor FILE e storia degli stati
const cqRelease = '6.16';
const cqBuildYear = '2026';
const cqDbName = 'cmdqat.que';
const cqTaskName = '\\CMDqatWorker';
const cqMaxOutput = 67108864; // 64 MiB per stdout/stderr e per esecuzione
const cqChunkBytes = 65536;
const cqHeartbeatSeconds = 2;
const cqOutputFlushMs = 2000; // limite temporale di persistenza output
const cqOutputFlushBytes = 16384; // flush anticipato per volume
const cqStaleSeconds = 120;
const cqTraceSeconds = 15; // traccia periodica, oltre a tutti i cambi di fase
const cqStreamRetries = 40; // letture fallite consecutive con processo ancora vivo
const cqExitDrainSeconds = 3; // tentativi per drenare socket non chiuse dopo la fine del processo
const cqErrorSummaryBytes = 4096; // solo presentazione -l, nessun parsing dei comandi
const cqRelayTailMs = 1800; // tempo per la consegna delle socket prima dell'exit del relay
const cqTailPollMs = 1000; // polling dell'output tail ogni secondo

function getRow(SQLite3 $db, string $sql, array $params = []): ?array
{ $stmt = $db->prepare($sql);
  foreach ($params as $name => $value)
  { $type = $value === null ? SQLITE3_NULL : (is_int($value) ? SQLITE3_INTEGER : SQLITE3_TEXT);
    $stmt->bindValue($name, $value, $type);
  }
  $result = $stmt->execute();
  $row = $result->fetchArray(SQLITE3_ASSOC);
  $result->finalize();
  return $row === false ? null : $row;
}

function putSql(SQLite3 $db, string $sql, array $params = [], array $blobs = []): void
{ $stmt = $db->prepare($sql);
  foreach ($params as $name => $value)
  { $type = in_array($name, $blobs, true) ? SQLITE3_BLOB
      : ($value === null ? SQLITE3_NULL : (is_int($value) ? SQLITE3_INTEGER : SQLITE3_TEXT));
    $stmt->bindValue($name, $value, $type);
  }
  $result = $stmt->execute();
  if ($result !== false) $result->finalize();
}

function inTransaction(SQLite3 $db, callable $action): mixed
{ $db->exec('BEGIN IMMEDIATE');
  try
  { $result = $action();
    $db->exec('COMMIT');
    return $result;
  }
  catch (Throwable $error)
  { $db->exec('ROLLBACK');
    throw $error;
  }
}

function nowMs(): int
{ return (int) floor(microtime(true) * 1000);
}

// Stringhe con byte/Unicode di controllo o codifica UTF-8 non valida: Base64 senza newline.
function traceIsBinary(string $value): bool
{ return preg_match('//u', $value) !== 1 || preg_match('/\p{C}/u', $value) === 1;
}

function traceSafeValue(mixed $value): mixed
{ if (is_string($value) && traceIsBinary($value))
    return ['encoding' => 'base64', 'value' => base64_encode($value)];
  if (is_array($value))
  { foreach ($value as $key => $item) $value[$key] = traceSafeValue($item);
  }
  return $value;
}

// -d legge anche gli eventi storici registrati prima della normalizzazione binaria.
function traceValueText(mixed $value): string
{ if (is_string($value) && traceIsBinary($value)) return 'base64:' . base64_encode($value);
  if (is_array($value) && ($value['encoding'] ?? null) === 'base64'
    && isset($value['value']) && is_string($value['value']))
    return 'base64:' . $value['value'];
  return json_encode(traceSafeValue($value)
    , JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
}

function traceEvent(SQLite3 $db, string $level, string $event, ?array $job = null
  , array $details = [], ?string $message = null): void
{ // Solo DB: nessun file di log. Telemetria best effort per non compromettere il worker.
  static $inside = false;
  if ($inside) return;
  $inside = true;
  try
  { $details = traceSafeValue($details);
    if ($message !== null && traceIsBinary($message))
    { $details['_messageEncoding'] = 'base64';
      $message = base64_encode($message);
    }
    putSql($db, 'INSERT INTO traceEvents(atMs,level,event,jobId,runId,workerPid,processPid,message,details)
      VALUES(:at,:level,:event,:job,:run,:worker,:pid,:message,:details)'
      , [':at' => nowMs(), ':level' => $level, ':event' => $event
       , ':job' => isset($job['id']) ? (int) $job['id'] : null
       , ':run' => isset($job['runId']) ? (int) $job['runId'] : null
       , ':worker' => ($GLOBALS['cqWorkerInvocation'] ?? false) ? getmypid() : null
       , ':pid' => $event !== 'worker.claimed' && isset($details['pid'])
         ? (int) $details['pid'] : null
       , ':message' => $message
       , ':details' => json_encode($details
         , JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)]);
  }
  catch (Throwable $error)
  { // SQLite indisponibile: inevitabile perdita della tracciatura; non scrivere su disco.
  }
  finally
  { $inside = false;
  }
}

function markPhase(SQLite3 $db, array $job, string $phase, array $details = []): void
{ putSql($db, 'UPDATE runTelemetry SET phase=:phase,phaseAtMs=:at,lastBeatMs=:at WHERE runId=:run'
    , [':phase' => $phase, ':at' => nowMs(), ':run' => (int) $job['runId']]);
  traceEvent($db, 'INFO', 'phase.' . $phase, $job, $details);
  if (isset($GLOBALS['cqWorkerContext']))
  { $GLOBALS['cqWorkerContext']['phase'] = $phase;
  }
}

function updateRunObservation(SQLite3 $db, array $job, int $cycles, ?int $lastOutput
  , ?bool $running, ?int $exitCode, bool $periodic = false): void
{ putSql($db, 'UPDATE runTelemetry SET lastBeatMs=:at,lastOutputMs=COALESCE(:out,lastOutputMs),
    selectCycles=:cycles,procRunning=:running,observedExitCode=COALESCE(:code,observedExitCode),
    exitObservedAtMs=CASE WHEN :code IS NULL THEN exitObservedAtMs
      ELSE COALESCE(exitObservedAtMs,:at) END WHERE runId=:run'
    , [':at' => nowMs(), ':out' => $lastOutput, ':cycles' => $cycles
     , ':running' => $running === null ? null : ($running ? 1 : 0)
     , ':code' => $exitCode, ':run' => (int) $job['runId']]);
  if ($periodic)
  { $row = getRow($db, 'SELECT stdoutBytes,stderrBytes,stdoutStored,stderrStored FROM runs WHERE id=:id'
      , [':id' => (int) $job['runId']]);
    traceEvent($db, 'DEBUG', 'capture.snapshot', $job
      , ['cycles' => $cycles, 'running' => $running, 'exitCodeObserved' => $exitCode
       , 'lastOutputMs' => $lastOutput, 'bytes' => $row]);
  }
}

function markFailure(SQLite3 $db, array $job, Throwable $error, string $phase): void
{ $message = get_class($error) . ': ' . $error->getMessage();
  traceEvent($db, 'ERROR', 'worker.exception', $job
    , ['phase' => $phase, 'exceptionFile' => $error->getFile(), 'exceptionLine' => $error->getLine()
     , 'stack' => substr($error->getTraceAsString(), 0, 24000)], $message);
  try
  { putSql($db, 'UPDATE runs SET lastError=:err WHERE id=:id'
      , [':err' => $message, ':id' => (int) $job['runId']]);
    putSql($db, "UPDATE jobs SET lastError=:err WHERE id=:id AND state='RUN'"
      , [':err' => $message, ':id' => (int) $job['id']]);
    putSql($db, 'UPDATE runTelemetry SET errorMessage=:err,errorAtMs=:now WHERE runId=:id'
      , [':err' => $message, ':now' => nowMs(), ':id' => (int) $job['runId']]);
  }
  catch (Throwable $ignored)
  {}
}

function registerWorkerDiagnostics(SQLite3 $db, string $token): void
{ $GLOBALS['cqWorkerContext'] = ['db' => $db, 'token' => $token
    , 'job' => null, 'phase' => 'worker.start', 'normal' => false];
  register_shutdown_function(function(): void
  { $ctx = $GLOBALS['cqWorkerContext'] ?? null;
    if ($ctx === null || $ctx['normal']) return;
    $last = error_get_last();
    $details = ['phase' => $ctx['phase'], 'lastPhpError' => $last
      , 'memoryUsage' => memory_get_usage(true), 'memoryPeak' => memory_get_peak_usage(true)];
    traceEvent($ctx['db'], 'ERROR', 'worker.unexpected_shutdown', $ctx['job'], $details
      , $last['message'] ?? 'Worker terminato senza chiusura regolare');
    try
    { putSql($ctx['db'], 'UPDATE workerSessions SET endedAtMs=:now,exitReason=:reason WHERE token=:token'
        , [':now' => nowMs(), ':reason' => 'unexpected_shutdown', ':token' => $ctx['token']]);
    }
    catch (Throwable $ignored)
    {}
  });
  set_error_handler(function(int $severity, string $message, string $file, int $line) use ($db): bool
  { if ((error_reporting() & $severity) !== 0)
      traceEvent($db, 'WARN', 'php.warning', $GLOBALS['cqWorkerContext']['job'] ?? null
        , ['severity' => $severity, 'file' => $file, 'line' => $line
         , 'phase' => $GLOBALS['cqWorkerContext']['phase'] ?? null], $message);
    return false; // lascia invariato il normale comportamento degli errori PHP
  });
}

// Controllo esclusivamente in lettura: nessuna modifica dello schema esistente.
// Null = schema compatibile; "NEW" = database realmente vuoto.
function schemaIssue(SQLite3 $db): ?string
{ $requiredVersion = cqVersion;
  $version = (int) $db->querySingle('PRAGMA user_version');
  $result = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'");
  $tables = [];
  while ($row = $result->fetchArray(SQLITE3_ASSOC)) $tables[$row['name']] = true;
  $result->finalize();
  if (!$tables && $version === 0) return 'NEW';
  if ($version !== $requiredVersion)
    return 'versione schema ' . $version . ', richiesta ' . $requiredVersion;
  $required = ['jobs','runs','outputChunks','runner','control','traceEvents','runTelemetry','workerSessions','fileMonitors','stateHistory'];
  foreach ($required as $table)
    if (!isset($tables[$table])) return 'tabella mancante: ' . $table;
  if (count($tables) !== count($required)) return 'tabelle non riconosciute';
  $columns = [
    'jobs' => ['id','command','arguments','workDir','state','createdAt','queuedAt','startedAt','endedAt','pid','exitCode','attempt','lastError'],
    'fileMonitors' => ['jobId','filePath','pollOn','cron','startAs','lastCheckMs','nextCheckAt','lastResult'],
    'stateHistory' => ['id','jobId','attempt','atMs','fromState','toState'],
    'runs' => ['id','jobId','attempt','startedAt','endedAt','pid','exitCode','lastError','stdoutBytes','stderrBytes','stdoutStored','stderrStored','stdoutTruncated','stderrTruncated'],
    'outputChunks' => ['id','runId','channel','data'],
    'runner' => ['id','token','workerPid','beatAt'],
    'control' => ['id','paused'],
    'traceEvents' => ['id','atMs','level','event','jobId','runId','workerPid','processPid','message','details'],
    'runTelemetry' => ['runId','phase','phaseAtMs','lastBeatMs','lastOutputMs','selectCycles','procRunning','observedExitCode','exitObservedAtMs','procCloseStartedAtMs','procCloseEndedAtMs','closeResult','processOpenedAtMs','errorMessage','errorAtMs'],
    'workerSessions' => ['id','token','workerPid','startedAtMs','endedAtMs','exitReason','phpVersion','phpBinary','os']
  ];
  foreach ($columns as $table => $expected)
  { $found = [];
    $info = $db->query('PRAGMA table_info("' . $table . '")');
    while ($row = $info->fetchArray(SQLITE3_ASSOC)) $found[] = $row['name'];
    $info->finalize();
    if ($found !== $expected) return 'colonne non compatibili: ' . $table;
  }
  $row = getRow($db, "SELECT sql FROM sqlite_master WHERE type='table' AND name='jobs'");
  $ddl = preg_replace('/\s+/', '', strtoupper((string) ($row['sql'] ?? '')));
  $expectedStates = "CHECK(STATEIN('F1ST','WAIT','SUSP','LAST','FILE','RUN','KILLING','KILLED','DONE','UDEL'))";
  if (!str_contains($ddl, $expectedStates))
    return 'vincolo degli stati jobs non compatibile con schema ' . $requiredVersion;
  foreach (['jobsStateOrder','outputRunId','traceJobOrder','traceEventOrder','fileMonitorDue','stateHistoryJobTry'] as $index)
    if (getRow($db, "SELECT name FROM sqlite_master WHERE type='index' AND name=:name",
      [':name' => $index]) === null) return 'indice mancante: ' . $index;
  foreach (['stateHistoryInsert','stateHistoryUpdate'] as $trigger)
    if (getRow($db,"SELECT name FROM sqlite_master WHERE type='trigger' AND name=:name",
      [':name'=>$trigger])===null) return 'trigger mancante: '.$trigger;
  return null;
}

// Richiamata esclusivamente su un DB nuovo o dopo --f esplicito e confermato.
function createSchema(SQLite3 $db): void
{ $db->exec("CREATE TABLE jobs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    command TEXT NOT NULL,
    arguments TEXT NOT NULL,
    workDir TEXT NOT NULL,
    state TEXT NOT NULL CHECK(state IN ('F1ST','WAIT','SUSP','LAST','FILE','RUN','KILLING','KILLED','DONE','UDEL')),
    createdAt INTEGER NOT NULL,
    queuedAt INTEGER NOT NULL,
    startedAt INTEGER,
    endedAt INTEGER,
    pid INTEGER,
    exitCode INTEGER,
    attempt INTEGER NOT NULL DEFAULT 0,
    lastError TEXT
  )");
  $db->exec('CREATE INDEX jobsStateOrder ON jobs(state,queuedAt,id)');
  $db->exec("CREATE TABLE runs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    jobId INTEGER NOT NULL REFERENCES jobs(id) ON DELETE CASCADE,
    attempt INTEGER NOT NULL,
    startedAt INTEGER NOT NULL,
    endedAt INTEGER,
    pid INTEGER,
    exitCode INTEGER,
    lastError TEXT,
    stdoutBytes INTEGER NOT NULL DEFAULT 0,
    stderrBytes INTEGER NOT NULL DEFAULT 0,
    stdoutStored INTEGER NOT NULL DEFAULT 0,
    stderrStored INTEGER NOT NULL DEFAULT 0,
    stdoutTruncated INTEGER NOT NULL DEFAULT 0,
    stderrTruncated INTEGER NOT NULL DEFAULT 0,
    UNIQUE(jobId,attempt)
  )");
  $db->exec("CREATE TABLE outputChunks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    runId INTEGER NOT NULL REFERENCES runs(id) ON DELETE CASCADE,
    channel TEXT NOT NULL CHECK(channel IN ('stdout','stderr')),
    data BLOB NOT NULL
  )");
  $db->exec('CREATE INDEX outputRunId ON outputChunks(runId,id)');
  $db->exec('CREATE TABLE runner (id INTEGER PRIMARY KEY CHECK(id=1), token TEXT, workerPid INTEGER, beatAt INTEGER)');
  $db->exec('CREATE TABLE control (id INTEGER PRIMARY KEY CHECK(id=1), paused INTEGER NOT NULL DEFAULT 0)');
  $db->exec('INSERT INTO control(id,paused) VALUES(1,0)');
  $db->exec('INSERT INTO runner(id,token,workerPid,beatAt) VALUES(1,NULL,NULL,NULL)');
  $db->exec("CREATE TABLE traceEvents (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    atMs INTEGER NOT NULL,
    level TEXT NOT NULL,
    event TEXT NOT NULL,
    jobId INTEGER REFERENCES jobs(id) ON DELETE CASCADE,
    runId INTEGER REFERENCES runs(id) ON DELETE CASCADE,
    workerPid INTEGER,
    processPid INTEGER,
    message TEXT,
    details TEXT
  )");
  $db->exec('CREATE INDEX traceJobOrder ON traceEvents(jobId,id)');
  $db->exec('CREATE INDEX traceEventOrder ON traceEvents(event,id)');
  $db->exec("CREATE TABLE runTelemetry (
    runId INTEGER PRIMARY KEY REFERENCES runs(id) ON DELETE CASCADE,
    phase TEXT NOT NULL,
    phaseAtMs INTEGER NOT NULL,
    lastBeatMs INTEGER,
    lastOutputMs INTEGER,
    selectCycles INTEGER NOT NULL DEFAULT 0,
    procRunning INTEGER,
    observedExitCode INTEGER,
    exitObservedAtMs INTEGER,
    procCloseStartedAtMs INTEGER,
    procCloseEndedAtMs INTEGER,
    closeResult INTEGER,
    processOpenedAtMs INTEGER,
    errorMessage TEXT,
    errorAtMs INTEGER
  )");
  $db->exec("CREATE TABLE workerSessions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    token TEXT NOT NULL UNIQUE,
    workerPid INTEGER NOT NULL,
    startedAtMs INTEGER NOT NULL,
    endedAtMs INTEGER,
    exitReason TEXT,
    phpVersion TEXT NOT NULL,
    phpBinary TEXT NOT NULL,
    os TEXT NOT NULL
  )");
  $db->exec("CREATE TABLE fileMonitors (
    jobId INTEGER PRIMARY KEY REFERENCES jobs(id) ON DELETE CASCADE,
    filePath TEXT NOT NULL,
    pollOn INTEGER NOT NULL DEFAULT 1 CHECK(pollOn IN (0,1)),
    cron TEXT NOT NULL,
    startAs TEXT NOT NULL CHECK(startAs IN ('WAIT','F1ST','LAST')),
    lastCheckMs INTEGER,
    nextCheckAt INTEGER NOT NULL,
    lastResult TEXT
  )");
  $db->exec('CREATE INDEX fileMonitorDue ON fileMonitors(pollOn,nextCheckAt)');
  $db->exec("CREATE TABLE stateHistory (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    jobId INTEGER NOT NULL REFERENCES jobs(id) ON DELETE CASCADE,
    attempt INTEGER NOT NULL,
    atMs INTEGER NOT NULL,
    fromState TEXT,
    toState TEXT NOT NULL
  )");
  $db->exec('CREATE INDEX stateHistoryJobTry ON stateHistory(jobId,attempt,id)');
  // Trigger: cattura anche le transizioni prodotte dal worker esistente.
  $db->exec("CREATE TRIGGER stateHistoryInsert AFTER INSERT ON jobs BEGIN
    INSERT INTO stateHistory(jobId,attempt,atMs,fromState,toState)
    VALUES(NEW.id,NEW.attempt,CAST(strftime('%s','now') AS INTEGER)*1000,NULL,NEW.state);
  END");
  $db->exec("CREATE TRIGGER stateHistoryUpdate AFTER UPDATE OF state ON jobs
    WHEN OLD.state<>NEW.state BEGIN
    INSERT INTO stateHistory(jobId,attempt,atMs,fromState,toState)
    VALUES(NEW.id,CASE WHEN OLD.state IN ('DONE','KILLED','UDEL')
      AND NEW.state IN ('WAIT','F1ST','LAST','SUSP') THEN NEW.attempt+1 ELSE NEW.attempt END,
      CAST(strftime('%s','now') AS INTEGER)*1000,OLD.state,NEW.state);
  END");
  $db->exec('PRAGMA user_version=' . cqVersion);
}

function getDb(bool $readOnly = false, bool $allowReset = false): SQLite3
{ $path = __DIR__ . DIRECTORY_SEPARATOR . cqDbName;
  if ($readOnly && !is_file($path))
    throw new RuntimeException('Database CMDqat inesistente: ' . $path);
  $db = new SQLite3($path, $readOnly ? SQLITE3_OPEN_READONLY
    : SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
  $db->enableExceptions(true);
  $db->busyTimeout(30000);
  // --f può aprire uno schema incompatibile, ma NON lo modifica prima della conferma.
  if ($allowReset) return $db;
  $issue = schemaIssue($db);
  if ($issue !== null && $issue !== 'NEW')
  { $db->close();
    throw new RuntimeException('Schema CMDqat incompatibile (' . $issue
      . '). Nessuna migrazione prevista: per reinizializzare usare cmdqat --f a coda e worker fermi. ATTENZIONE: --f elimina tutto lo storico e gli output.');
  }
  if ($readOnly)
  { if ($issue === 'NEW') throw new RuntimeException('Schema CMDqat non inizializzato.');
    $db->exec('PRAGMA query_only=ON');
    return $db;
  }
  if ($issue === 'NEW') $db->exec('PRAGMA auto_vacuum=FULL');
  $mode = strtolower((string) $db->querySingle('PRAGMA journal_mode=WAL'));
  if ($mode !== 'wal') throw new RuntimeException('Impossibile attivare SQLite WAL.');
  $db->exec('PRAGMA synchronous=FULL');
  $db->exec('PRAGMA foreign_keys=ON');
  if ($issue === 'NEW') inTransaction($db, function() use ($db): void { createSchema($db); });
  return $db;
}

function getRunner(SQLite3 $db): array
{ return getRow($db, 'SELECT token,workerPid,beatAt FROM runner WHERE id=1') ?? [];
}

function isPaused(SQLite3 $db): bool
{ return (int) ($db->querySingle('SELECT paused FROM control WHERE id=1') ?? 0) === 1;
}

function hasRunning(SQLite3 $db): bool
{ return getRow($db, "SELECT id FROM jobs WHERE state IN ('RUN','KILLING') LIMIT 1") !== null;
}

function isStale(array $runner): bool
{ return ($runner['token'] ?? null) !== null
    && (time() - (int) ($runner['beatAt'] ?? 0)) > cqStaleSeconds;
}

// true = presente; false = assente; null = non verificabile, quindi NON recuperare automaticamente.
function isProcessAlive(int $pid): ?bool
{ if ($pid <= 0) return null;
  if (PHP_OS_FAMILY !== 'Windows')
  { if (!function_exists('posix_kill')) return null;
    if (@posix_kill($pid, 0)) return true;
    return function_exists('posix_get_last_error') && posix_get_last_error() === 1 ? true : false;
  }
  $pipes = [];
  $process = @proc_open(
    ['tasklist.exe', '/FI', 'PID eq ' . $pid, '/FO', 'CSV', '/NH']
    , [0 => ['file', 'NUL', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']]
    , $pipes, null, null, ['bypass_shell' => true, 'create_new_console' => false]
  );
  if (!is_resource($process)) return null;
  $output = stream_get_contents($pipes[1]);
  $errors = stream_get_contents($pipes[2]);
  fclose($pipes[1]);
  fclose($pipes[2]);
  $code = proc_close($process);
  if ($code !== 0 || $output === false || $errors === false || trim($errors) !== '') return null;
  foreach (preg_split('/\r?\n/', $output) as $line)
  { $fields = str_getcsv($line, ',', '"', '');
    if (count($fields) >= 2 && ctype_digit(trim($fields[1])) && (int) trim($fields[1]) === $pid)
      return true;
  }
  return false;
}

function quoteArg(string $value): string
{ if ($value === '' || strpbrk($value, " \t\"&|<>^()") !== false)
    return '"' . str_replace('"', '""', $value) . '"';
  return $value;
}

function showCommand(array $parts): string
{ return implode(' ', array_map('quoteArg', $parts));
}

function startWorker(): bool
{ if (PHP_OS_FAMILY !== 'Windows')
    throw new RuntimeException('CMDqat richiede Windows Task Scheduler.');
  $pipes = [];
  $process = @proc_open(['schtasks.exe', '/Run', '/TN', cqTaskName]
    , [0 => ['file','NUL','r'], 1 => ['pipe','w'], 2 => ['pipe','w']]
    , $pipes, null, null, ['bypass_shell' => true]);
  if (!is_resource($process)) return false;
  $out = stream_get_contents($pipes[1]);
  $err = stream_get_contents($pipes[2]);
  fclose($pipes[1]);
  fclose($pipes[2]);
  $code = proc_close($process);
  if ($code !== 0)
    fwrite(STDERR, 'Task Scheduler: ' . trim((string) $err . ' ' . (string) $out) . PHP_EOL);
  return $code === 0;
}

function wakeQueue(SQLite3 $db): void
{ if (isPaused($db)) return;
  $wait = getRow($db, "SELECT id FROM jobs WHERE state IN ('F1ST','WAIT','LAST') LIMIT 1") !== null;
  $runner = getRunner($db);
  if (!$wait && !(isStale($runner) && hasRunning($db))) return;
  if ($runner['token'] !== null && !isStale($runner)) return;
  traceEvent($db, 'INFO', 'worker.task_start_requested', null, ['parentPid' => getmypid()]);
  if (!startWorker())
  { traceEvent($db, 'ERROR', 'worker.task_start_failed', null);
    fwrite(STDERR, 'Avvio fallito: verifica l\'attivita pianificata ' . cqTaskName . PHP_EOL);
  }
  else traceEvent($db, 'INFO', 'worker.task_start_dispatched');
}

function pauseQueue(SQLite3 $db): void
{ inTransaction($db, function() use ($db): void
  { putSql($db, 'UPDATE control SET paused=1 WHERE id=1');
  });
  traceEvent($db, 'INFO', 'queue.paused');
  echo 'CMDqat PAUSED: il RUN continua; nessun nuovo job sara avviato.' . PHP_EOL;
}

function resumeQueue(SQLite3 $db): void
{ inTransaction($db, function() use ($db): void
  { putSql($db, 'UPDATE control SET paused=0 WHERE id=1');
  });
  traceEvent($db, 'INFO', 'queue.resumed');
  echo 'CMDqat ACTIVE: coda riabilitata.' . PHP_EOL;
  wakeQueue($db);
}

function addJob(SQLite3 $db, array $args, string $state, ?array $monitor = null): void
{ $workDir = getcwd();
  if ($workDir === false || count($args) === 0 || trim($args[0]) === '')
    throw new RuntimeException('Comando vuoto o directory corrente non disponibile.');
  if ($monitor !== null)
    $args = array_map(static fn(string $arg): string => str_replace('$f', $monitor['path'], $arg), $args);
  $command = showCommand($args);
  $serialized = json_encode($args, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
  $id = inTransaction($db, function() use ($db, $command, $serialized, $workDir, $state, $monitor): int
  { putSql($db, "INSERT INTO jobs(command,arguments,workDir,state,createdAt,queuedAt)
      VALUES(:cmd,:args,:wd,:state,:now,:now)"
      , [':cmd' => $command, ':args' => $serialized, ':wd' => $workDir
       , ':state' => $state, ':now' => time()]);
    $id = (int) $db->lastInsertRowID();
    if ($monitor !== null)
      putSql($db, 'INSERT INTO fileMonitors(jobId,filePath,pollOn,cron,startAs,nextCheckAt)
        VALUES(:id,:path,:on,:cron,:sas,:next)', [':id'=>$id, ':path'=>$monitor['path']
        , ':on'=>$monitor['on'], ':cron'=>$monitor['cron'], ':sas'=>$monitor['sas']
        , ':next'=>cronNext($monitor['cron'], time())]);
    return $id;
  });
  traceEvent($db, 'INFO', 'job.queued', ['id' => $id], ['workDir' => $workDir, 'state' => $state]);
  echo $state, ' #', $id, ' - pwd: ', $workDir, PHP_EOL;
  if ($state !== 'SUSP' && $state !== 'FILE') wakeQueue($db);
}

function dateText(mixed $when): string
{ return $when === null ? '-' : date('Y-m-d H:i:s', (int) $when);
}

function dateMsText(mixed $when): string
{ return $when === null ? '-' : date('Y-m-d H:i:s', intdiv((int) $when, 1000))
    . sprintf('.%03d', (int) $when % 1000);
}

// Preleva solamente gli ultimi byte gia memorizzati: il comando non viene interpretato.
function getOutputTail(SQLite3 $db, int $jobId, int $attempt, string $channel): string
{ $run = getRow($db, 'SELECT id FROM runs WHERE jobId=:job AND attempt=:attempt'
    , [':job' => $jobId, ':attempt' => $attempt]);
  if ($run === null) return '';
  $stmt = $db->prepare('SELECT data FROM outputChunks WHERE runId=:run AND channel=:channel ORDER BY id DESC');
  $stmt->bindValue(':run', (int) $run['id'], SQLITE3_INTEGER);
  $stmt->bindValue(':channel', $channel, SQLITE3_TEXT);
  $result = $stmt->execute();
  $tail = '';
  while ($row = $result->fetchArray(SQLITE3_ASSOC))
  { $tail = $row['data'] . $tail;
    if (strlen($tail) >= cqErrorSummaryBytes) break;
  }
  $result->finalize();
  return substr($tail, -cqErrorSummaryBytes);
}

function getErrorSummary(SQLite3 $db, int $jobId, int $attempt): ?array
{ foreach (['stderr','stdout'] as $channel)
  { $content = getOutputTail($db, $jobId, $attempt, $channel);
    if ($content === '') continue;
    $content = preg_replace('/\x1b\[[0-9;?]*[ -\/]*[@-~]/', '', $content);
    $content = str_replace("\0", '', $content);
    $lines = preg_split('/\r\n|\r|\n/', $content);
    $messages = [];
    foreach ($lines as $line)
    { $line = trim(preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', '', $line));
      if ($line !== '') $messages[] = $line;
    }
    if (!$messages) continue;
    $messages = array_slice($messages, -3);
    foreach ($messages as &$line)
      if (strlen($line) > 350) $line = '...' . substr($line, -347);
    unset($line);
    return [$channel, $messages];
  }
  return null;
}

// I filtri di -l sono una unione logica: WAIT,DONE,ERR include ciascuna selezione.
// Nessuna interpolazione di valori esterni nelle query SQL.
function parseListFilters(string $text): ?array
{ $allowed = ['F1ST','WAIT','SUSP','LAST','FILE','RUN','KILL','DONE','UDEL','ERR','NEXT'];
  $filters = [];
  foreach (explode(',', strtoupper($text)) as $token)
  { $token = trim($token);
    if ($token === '' || !in_array($token, $allowed, true)) return null;
    if (!in_array($token, $filters, true)) $filters[] = $token;
  }
  if (in_array('NEXT', $filters, true) && count($filters) !== 1) return null;
  return $filters;
}

function listJobs(SQLite3 $db, ?array $filters): void
{ $next = $filters === ['NEXT'];
  $sql = 'SELECT id,command,workDir,state,queuedAt,startedAt,endedAt,pid,exitCode,attempt,lastError FROM jobs';
  if ($filters === null && getRow($db, "SELECT id FROM jobs WHERE state='RUN' LIMIT 1") !== null)
    $filters = ['RUN'];
  if ($next) $filters = ['F1ST','WAIT','LAST','SUSP'];
  if ($filters !== null)
  { $where = [];
    foreach ($filters as $filter)
    { if ($filter === 'KILL') $where[] = "state IN ('KILLING','KILLED')";
      elseif ($filter === 'ERR') $where[] = 'exitCode IS NOT NULL AND exitCode<>0';
      else $where[] = "state='" . $filter . "'";
    }
    $sql .= ' WHERE (' . implode(' OR ', $where) . ')';
  }
  $sql .= " ORDER BY CASE state WHEN 'RUN' THEN 0 WHEN 'KILLING' THEN 0
    WHEN 'F1ST' THEN 1 WHEN 'WAIT' THEN 2 WHEN 'LAST' THEN 3 WHEN 'FILE' THEN 4 ELSE 5 END,
    CASE WHEN state IN ('DONE','KILLED') THEN -id ELSE queuedAt END, id";
  $result = $db->query($sql);
  $count = 0;
  while ($job = $result->fetchArray(SQLITE3_ASSOC))
  { $count++;
    printf('#%-7d %-7s PID:%-7s RC:%-5s TRY:%-3d %s' . PHP_EOL
      , $job['id'], $job['state'], $job['pid'] ?? '-', $job['exitCode'] ?? '-', $job['attempt'], $job['command']);
    echo '         pwd: ' . $job['workDir'] . PHP_EOL;
    echo '         wait: ' . dateText($job['queuedAt'])
      . '  start: ' . dateText($job['startedAt'])
      . '  end: ' . dateText($job['endedAt']) . PHP_EOL;
    if ($job['lastError'] !== null) echo '         info: ' . $job['lastError'] . PHP_EOL;
    if ($job['state'] === 'DONE' && $job['exitCode'] !== null && (int) $job['exitCode'] !== 0)
    { $summary = getErrorSummary($db, (int) $job['id'], (int) $job['attempt']);
      if ($summary === null)
        echo '         info: Terminato con exit code ', $job['exitCode']
          , '; nessun messaggio restituito/acquisito.', PHP_EOL;
      else
      { [$channel, $lines] = $summary;
        foreach ($lines as $line)
          echo '         ', $channel, ': ', $line, PHP_EOL;
      }
    }
    if (in_array($job['state'], ['RUN','KILLING'], true))
    { $telemetry = getRow($db, 'SELECT t.phase,t.lastBeatMs,t.lastOutputMs,t.observedExitCode,
        r.stdoutBytes,r.stderrBytes FROM runTelemetry t JOIN runs r ON r.id=t.runId
        WHERE r.jobId=:id AND r.attempt=:attempt'
        , [':id' => (int) $job['id'], ':attempt' => (int) $job['attempt']]);
      if ($telemetry !== null)
      { echo '         trace: ', $telemetry['phase']
          , '  workerBeat: ', dateMsText($telemetry['lastBeatMs'])
          , '  lastOutput: ', dateMsText($telemetry['lastOutputMs']), PHP_EOL;
        echo '         bytes: stdout=', $telemetry['stdoutBytes']
          , '  stderr=', $telemetry['stderrBytes']
          , '  observedRC=', $telemetry['observedExitCode'] ?? '-', PHP_EOL;
      }
    }
  }
  $result->finalize();
  if ($count === 0) echo 'Nessun processo.' . PHP_EOL;
  echo 'Stato coda: ', isPaused($db) ? 'PAUSED' : 'ACTIVE', PHP_EOL;
  $runner = getRunner($db);
  if (isStale($runner)) echo 'ATTENZIONE: heartbeat worker scaduto (PID ' . ($runner['workerPid'] ?? '-') . ').' . PHP_EOL;
  if (hasRunning($db) && ($runner['token'] === null || isStale($runner)))
    echo 'ATTENZIONE: processo RUN da verificare; nessuna sovrapposizione automatica.' . PHP_EOL;
  // Solo consultazione: non avviare task, non registrare traceEvents.
}

// -lo: da una a tre chiavi distinte fra i (ID), s (stato), t (ultimo try).
// Senza -lo l'ordinamento di -ll rimane per ID decrescente.
function parseCompactOrder(string $spec): ?array
{ $items = explode(',', strtolower($spec));
  if (count($items) < 1 || count($items) > 3) return null;
  $order = [];
  $seen = [];
  foreach ($items as $item)
  { if (preg_match('/^(-?)([ist])$/D', $item, $match) !== 1) return null;
    $key = $match[2];
    if (isset($seen[$key])) return null;
    $seen[$key] = true;
    $order[] = [$key, $match[1] === '-'];
  }
  return $order;
}

function compactOrderSql(array $order): string
{ $parts = [];
  $hasId = false;
  foreach ($order as [$key, $reverse])
  { $direction = $reverse ? 'DESC' : 'ASC';
    if ($key === 'i')
    { $parts[] = 'j.id ' . $direction;
      $hasId = true;
    }
    elseif ($key === 's')
      $parts[] = "CASE WHEN j.state='RUN' THEN 0 WHEN j.state='F1ST' THEN 1
        WHEN j.state='WAIT' THEN 2 WHEN j.state='LAST' THEN 3 WHEN j.state='SUSP' THEN 4 WHEN j.state='FILE' THEN 5
        WHEN j.state='DONE' AND j.exitCode IS NOT NULL AND j.exitCode<>0 THEN 8
        WHEN j.state='DONE' THEN 5
        WHEN j.state IN ('KILLING','KILLED') THEN 6
        WHEN j.state='UDEL' THEN 7 ELSE 9 END " . $direction;
    elseif ($key === 't')
    { $parts[] = '(r.startedAt IS NULL) ASC';
      $parts[] = 'r.startedAt ' . $direction;
    }
  }
  // Ordine stabile se le chiavi richieste non distinguono due job.
  if (!$hasId) $parts[] = 'j.id DESC';
  return implode(', ', $parts);
}

// Il primo argomento e' recuperato dal JSON originale, senza spezzare nomi
// fra virgolette o percorsi con spazi. Il resto resta identico al comando salvato.
function compactCommandParts(array $job): array
{ $command = str_replace(["\r", "\n"], ['\\r', '\\n'], (string) $job['command']);
  $args = json_decode((string) $job['arguments'], true);
  if (is_array($args) && isset($args[0]) && is_string($args[0]))
  { $program = str_replace(["\r", "\n"], ['\\r', '\\n'], quoteArg($args[0]));
    if ($command === $program) return [$program, ''];
    if (str_starts_with($command, $program . ' '))
      return [$program, substr($command, strlen($program) + 1)];
  }
  // Compatibilita' con eventuali record inseriti da altri strumenti.
  if (preg_match('/^("(?:[^"]|"")*"|[^ ]+)(?: (.*))?$/sD', $command, $match) === 1)
    return [$match[1], $match[2] ?? ''];
  return [$command, ''];
}

function compactCommandWidth(string $name): int
{ if (function_exists('mb_strwidth') && mb_check_encoding($name, 'UTF-8'))
    return mb_strwidth($name, 'UTF-8');
  if (function_exists('iconv_strlen'))
  { $width = @iconv_strlen($name, 'UTF-8');
    if ($width !== false) return $width;
  }
  return strlen($name);
}

// -ll: stessi filtri di -l, con output compatto e ordinamento -lo: opzionale.
// Due letture in una transazione per allineare le colonne senza caricare
// l'intero storico in memoria, usando una fotografia SQLite consistente.
function listCompactJobs(SQLite3 $db, ?array $filters, array $order): void
{ $sql = 'SELECT j.id,j.state,j.pid,j.exitCode,j.attempt,j.command,j.arguments,
    r.startedAt AS lastTryAt,m.pollOn AS filePollOn,m.nextCheckAt AS fileNextCheckAt FROM jobs j
    LEFT JOIN runs r ON r.jobId=j.id AND r.attempt=j.attempt
    LEFT JOIN fileMonitors m ON m.jobId=j.id';
  if ($filters === ['NEXT']) $filters = ['F1ST','WAIT','LAST','SUSP'];
  if ($filters !== null)
  { $where = [];
    foreach ($filters as $filter)
    { if ($filter === 'KILL') $where[] = "j.state IN ('KILLING','KILLED')";
      elseif ($filter === 'ERR') $where[] = 'j.exitCode IS NOT NULL AND j.exitCode<>0';
      else $where[] = "j.state='" . $filter . "'";
    }
    $sql .= ' WHERE (' . implode(' OR ', $where) . ')';
  }
  $sql .= ' ORDER BY ' . compactOrderSql($order);
  $db->exec('BEGIN');
  try
  { $maxWidth = 0;
    $result = $db->query($sql);
    try
    { while ($job = $result->fetchArray(SQLITE3_ASSOC))
      { [$name] = compactCommandParts($job);
        $maxWidth = max($maxWidth, compactCommandWidth($name));
      }
    }
    finally { $result->finalize(); }
    $result = $db->query($sql);
    try
    { while ($job = $result->fetchArray(SQLITE3_ASSOC))
      { [$name, $args] = compactCommandParts($job);
        // Per FILE mostra la prossima scadenza, oppure 'off' se il polling e disabilitato.
        // Per ogni altro stato conserva il timestamp dell'ultimo tentativo.
        $when = $job['state'] === 'FILE'
          ? ((int)($job['filePollOn'] ?? 0) === 1 ? dateText($job['fileNextCheckAt']) : 'off')
          : dateText($job['lastTryAt']);
        $padding = $args === '' ? '' : str_repeat(' ', max(1, $maxWidth - compactCommandWidth($name) + 1));
        printf('#%-7d %-7s PID:%-7s RC:%-5s TRY:%-3d %-19s   %s%s%s' . PHP_EOL
          , $job['id'], $job['state'], $job['pid'] ?? '-', $job['exitCode'] ?? '-'
          , $job['attempt'], $when, $name, $padding, $args);
      }
    }
    finally { $result->finalize(); }
  }
  finally { $db->exec('ROLLBACK'); }
}

// -m: ID o stato origine in coda; UDEL e terminale e si riaccoda solo con -r.
function moveJobs(SQLite3 $db, int|string $selector, string $state): void
{ $allowed = ['F1ST','WAIT','SUSP','LAST','UDEL'];
  $fileSelector = is_string($selector) && preg_match('/^FILE(?:,(ON|OFF))?$/D', $selector, $match);
  if ($fileSelector)
  { if (!in_array($state, ['ON','OFF','UDEL'], true))
      throw new RuntimeException('Per FILE sono consentiti solo ON, OFF, UDEL.');
    $where = "j.state='FILE'";
    if (!empty($match[1])) $where .= ' AND m.pollOn=' . ($match[1] === 'ON' ? '1' : '0');
    $changed = inTransaction($db, function() use ($db,$where,$state): int
    { $ids = [];
      $q = $db->query('SELECT j.id,m.pollOn FROM jobs j JOIN fileMonitors m ON m.jobId=j.id WHERE ' . $where . ' ORDER BY j.id');
      while ($r=$q->fetchArray(SQLITE3_ASSOC)) $ids[]=$r;
      $q->finalize();
      foreach ($ids as $r)
      { $id=(int)$r['id'];
        if ($state==='UDEL') putSql($db,"UPDATE jobs SET state='UDEL',endedAt=:at WHERE id=:id AND state='FILE'",[':id'=>$id,':at'=>time()]);
        else
        { $mon=getRow($db,'SELECT cron FROM fileMonitors WHERE jobId=:id',[':id'=>$id]);
          putSql($db,"UPDATE fileMonitors SET pollOn=:on,nextCheckAt=:next,
            lastResult=CASE WHEN lastResult='READY_PENDING' THEN NULL ELSE lastResult END WHERE jobId=:id",
            [':on'=>$state==='ON'?1:0,':next'=>cronNext($mon['cron'],time()),':id'=>$id]);
          traceEvent($db,'INFO','file.polling_changed',['id'=>$id],['polling'=>$state]);
        }
      }
      return count($ids);
    });
    echo $selector, ' -> ', $state, ': ', $changed, ' job selezionati.', PHP_EOL;
    return;
  }
  if (is_int($selector))
  { $id = $selector;
    $result = inTransaction($db, function() use ($db,$id,$state,$allowed): ?array
    { $job = getRow($db,'SELECT state FROM jobs WHERE id=:id',[':id'=>$id]);
      if ($job===null) return null;
      $from=$job['state'];
      if ($from==='FILE')
      { if (!in_array($state,['ON','OFF','UDEL'],true)) return null;
        if ($state==='UDEL') putSql($db,"UPDATE jobs SET state='UDEL',endedAt=:now WHERE id=:id AND state='FILE'",[':now'=>time(),':id'=>$id]);
        else
        { $mon=getRow($db,'SELECT cron FROM fileMonitors WHERE jobId=:id',[':id'=>$id]);
          putSql($db,"UPDATE fileMonitors SET pollOn=:on,nextCheckAt=:next,
            lastResult=CASE WHEN lastResult='READY_PENDING' THEN NULL ELSE lastResult END WHERE jobId=:id",
            [':on'=>$state==='ON'?1:0,':next'=>cronNext($mon['cron'],time()),':id'=>$id]);
          traceEvent($db,'INFO','file.polling_changed',['id'=>$id],['polling'=>$state]);
        }
      }
      else
      { if (!in_array($from,['F1ST','WAIT','SUSP','LAST'],true) || !in_array($state,$allowed,true) || $from===$state) return null;
        putSql($db,'UPDATE jobs SET state=:to WHERE id=:id AND state=:from',[':to'=>$state,':id'=>$id,':from'=>$from]);
      }
      return [$from,$state];
    });
    if ($result===null) throw new RuntimeException('Transizione non consentita per il job #' . $id . '.');
    echo '#', $id, ': ', $result[0], ' -> ', $result[1], PHP_EOL;
  }
  else
  { if (!in_array($selector,['F1ST','WAIT','SUSP','LAST'],true) || !in_array($state,$allowed,true))
      throw new RuntimeException('Selettore o destinazione -m non ammessi.');
    if ($selector===$state) { echo 'Nessuna modifica.',PHP_EOL; return; }
    $count=inTransaction($db,function()use($db,$selector,$state):int
    { putSql($db,'UPDATE jobs SET state=:to WHERE state=:from',[':to'=>$state,':from'=>$selector]);
      return $db->changes();
    });
    echo $selector,' -> ',$state,': ',$count,' job aggiornati.',PHP_EOL;
  }
  if (in_array($state,['F1ST','WAIT','LAST'],true)) wakeQueue($db);
}

function rerunJob(SQLite3 $db, int $id, string $state): void
{ $updated = inTransaction($db, function() use ($db, $id, $state): bool
  { $job = getRow($db, 'SELECT state FROM jobs WHERE id=:id', [':id' => $id]);
    if ($job === null || !in_array($job['state'], ['DONE','KILLED','UDEL'], true)) return false;
    putSql($db, "UPDATE jobs SET state=:state,queuedAt=:now,
      startedAt=NULL,endedAt=NULL,pid=NULL,exitCode=NULL,lastError=NULL WHERE id=:id"
      , [':state' => $state, ':now' => time(), ':id' => $id]);
    return true;
  });
  if (!$updated)
  { echo 'Il processo #' . $id . ' non e in DONE/KILLED/UDEL.' . PHP_EOL;
    return;
  }
  traceEvent($db, 'INFO', 'job.requeued', ['id' => $id], ['state' => $state]);
  echo $state, ' #', $id, ': storico delle esecuzioni mantenuto.', PHP_EOL;
  if ($state !== 'SUSP') wakeQueue($db);
}

// --z: elimina solo stati terminali DONE/KILLED/UDEL (ERR = DONE con RC diverso da zero).
function purgePredicate(string $selector): array
{ $filter = strtoupper($selector);
  if (in_array($filter, ['DONE','UDEL'], true))
    return ['state=:state', [':state' => $filter]];
  if ($filter === 'KILL') return ["state IN ('KILLING','KILLED')", []];
  if ($filter === 'ERR') return ['exitCode IS NOT NULL AND exitCode<>0', []];
  $singleId = getId($selector);
  if ($singleId !== null) return ['id=:id', [':id' => $singleId]];
  if (!preg_match('/^(\d+)-(\d+)$/D', $selector, $match))
    throw new RuntimeException('Selezione --z non valida: usare id, a-b, DONE, KILL, UDEL oppure ERR.');
  $from = getId($match[1]);
  $to = getId($match[2]);
  if ($from === null || $to === null || $from > $to)
    throw new RuntimeException('ID/intervallo --z non valido.');
  return ['id BETWEEN :from AND :to', [':from' => $from, ':to' => $to]];
}

function selectedPurgeJobs(SQLite3 $db, string $predicate, array $params): array
{ $stmt = $db->prepare('SELECT id,state,exitCode FROM jobs WHERE ' . $predicate . ' ORDER BY id');
  foreach ($params as $name => $value)
  { $type = is_int($value) ? SQLITE3_INTEGER : SQLITE3_TEXT;
    $stmt->bindValue($name, $value, $type);
  }
  $result = $stmt->execute();
  $selected = [];
  while ($row = $result->fetchArray(SQLITE3_ASSOC))
    $selected[(int) $row['id']] = [$row['state'], $row['exitCode']];
  $result->finalize();
  return $selected;
}

// Valida l'intero insieme, senza filtrarne silenziosamente una parte.
// KILL corrisponde a KILLED; ERR e un DONE con exitCode diverso da zero.
function validatePurgeJobs(array $jobs): void
{ foreach ($jobs as $id => $job)
    if (!in_array($job[0], ['DONE','KILLED','UDEL'], true))
      throw new RuntimeException('--z rifiutato: job #' . $id . ' in stato ' . $job[0]
        . '; ammessi esclusivamente DONE, KILL, UDEL oppure ERR. Nessuna cancellazione.');
}

function clearJobs(SQLite3 $db, string $selector): void
{ [$predicate, $params] = purgePredicate($selector);
  $initial = selectedPurgeJobs($db, $predicate, $params);
  $count = count($initial);
  if ($count === 0)
  { echo 'Nessun processo selezionato: nessuna modifica.' . PHP_EOL;
    return;
  }
  validatePurgeJobs($initial);
  if ($count > 3)
  { echo 'ATTENZIONE: --z ', $selector, ' eliminera ', $count,
      ' job e tutti i relativi tentativi, output e log dal database.', PHP_EOL;
    $code = (string) random_int(1000, 9999);
    echo 'Per confermare, digita questo numero: ' . $code . PHP_EOL . '> ';
    $answer = fgets(STDIN);
    if ($answer === false || trim($answer) !== $code)
    { echo 'Conferma errata/assente: nessuna modifica.' . PHP_EOL;
      return;
    }
  }
  $deleted = inTransaction($db, function() use ($db, $predicate, $params, $initial): int
  { // La selezione non deve cambiare tra la conferma e il DELETE.
    $current = selectedPurgeJobs($db, $predicate, $params);
    if ($current !== $initial)
      throw new RuntimeException('Selezione --z cambiata nel frattempo: cancellazione annullata.');
    validatePurgeJobs($current);
    putSql($db, 'DELETE FROM jobs WHERE ' . $predicate, $params);
    if ($db->changes() !== count($initial))
      throw new RuntimeException('Conteggio cancellazioni inatteso: transazione annullata.');
    return count($initial);
  });
  traceEvent($db, 'INFO', 'db.jobs_deleted', null
    , ['selector' => $selector, 'count' => $deleted]);
  echo 'Eliminati dal database ', $deleted, ' processi e i relativi tentativi/output.' . PHP_EOL;
}

// --f e' il reset totale esplicito, senza alcuna migrazione o backup.
// Ricrea le tabelle solo dopo conferma. Non elimina il file .que o file multimediali.
function flushDb(SQLite3 $db): void
{ $issue = schemaIssue($db);
  $knownTables = ['runTelemetry','outputChunks','traceEvents','runs','workerSessions'
    ,'fileMonitors','stateHistory','jobs','runner','control'];
  $result = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'");
  $present = [];
  while ($row = $result->fetchArray(SQLITE3_ASSOC)) $present[$row['name']] = true;
  $result->finalize();
  foreach (array_keys($present) as $table)
    if (!in_array($table, $knownTables, true))
      throw new RuntimeException('DB contiene tabelle estranee (' . $table . '): --f rifiutato.');
  if (isset($present['jobs']))
  { $info = $db->query('PRAGMA table_info("jobs")');
    $hasState = false;
    while ($row = $info->fetchArray(SQLITE3_ASSOC))
      if ($row['name'] === 'state') $hasState = true;
    $info->finalize();
    if (!$hasState) throw new RuntimeException('Impossibile verificare jobs.state: --f rifiutato.');
    if (getRow($db, "SELECT id FROM jobs WHERE state IN ('RUN','KILLING') LIMIT 1") !== null)
      throw new RuntimeException('--f rifiutato: ci sono processi RUN/KILLING.');
  }
  if (isset($present['runner']))
  { $runner = getRunner($db);
    if (($runner['token'] ?? null) !== null)
    { $pid = (int) ($runner['workerPid'] ?? 0);
      if (isProcessAlive($pid) !== false)
        throw new RuntimeException('--f rifiutato: worker attivo o stato worker non verificabile.');
    }
  }
  if ($issue !== null && $issue !== 'NEW')
    echo 'Schema incompatibile: ' . $issue . PHP_EOL;
  echo 'ATTENZIONE: --f elimina TUTTI i job, lo storico e gli output dal DB,', PHP_EOL;
  echo 'e ricrea da zero lo schema SQLite v', cqVersion, '. Non elimina file multimediali.', PHP_EOL;
  $code = (string) random_int(1000, 9999);
  echo 'Per confermare, digita questo numero: ' . $code . PHP_EOL . '> ';
  $answer = fgets(STDIN);
  if ($answer === false || trim($answer) !== $code)
  { echo 'Conferma errata/assente: nessuna modifica.' . PHP_EOL;
    return;
  }
  // Impostazioni del nuovo database: nessuna modifica avviene prima della conferma.
  $mode = strtolower((string) $db->querySingle('PRAGMA journal_mode=WAL'));
  if ($mode !== 'wal') throw new RuntimeException('Impossibile attivare SQLite WAL: --f annullato.');
  $db->exec('PRAGMA synchronous=FULL');
  // Esclusione FK temporanea SOLO per la ricreazione esplicitamente richiesta.
  $db->exec('PRAGMA foreign_keys=OFF');
  try
  { inTransaction($db, function() use ($db, $knownTables, $present): void
    { if (isset($present['jobs']) &&
        getRow($db, "SELECT id FROM jobs WHERE state IN ('RUN','KILLING') LIMIT 1") !== null)
        throw new RuntimeException('Nel frattempo e iniziato un RUN/KILLING: reset annullato.');
      if (isset($present['runner']))
      { $runner = getRunner($db);
        if (($runner['token'] ?? null) !== null
          && isProcessAlive((int) ($runner['workerPid'] ?? 0)) !== false)
          throw new RuntimeException('Worker attivo: reset annullato.');
      }
      foreach ($knownTables as $table)
        $db->exec('DROP TABLE IF EXISTS "' . $table . '"');
      createSchema($db);
      $foreignKeys = $db->query('PRAGMA foreign_key_check');
      $invalid = $foreignKeys->fetchArray(SQLITE3_ASSOC);
      $foreignKeys->finalize();
      if ($invalid !== false)
        throw new RuntimeException('Foreign key non valide dopo --f: reset annullato.');
    });
  }
  finally
  { $db->exec('PRAGMA foreign_keys=ON');
  }
  echo 'Database reinizializzato: schema v', cqVersion, ', nessun job.', PHP_EOL;
}

// Risoluzione del solo programma (non delle istruzioni contenute in comandi/batch).
// L'identita del PID viene verificata per evitare di colpire processi omonimi
// dopo un riutilizzo del PID (soprattutto dopo una ripartenza non presidiata).
function verifyRelayPid(int $pid, int $openedAtMs): ?bool
{ if (PHP_OS_FAMILY !== 'Windows' || $pid <= 0 || $openedAtMs <= 0) return null;
  $ps = (getenv('SystemRoot') ?: 'C:\\Windows') . '\\System32\\WindowsPowerShell\\v1.0\\powershell.exe';
  if (!is_file($ps)) return null;
  $script = '$p=Get-CimInstance Win32_Process -Filter "ProcessId=' . $pid . '" -ErrorAction Stop;'
    . 'if($null -eq $p){Write-Output MISSING;exit 0};'
    . '$d=$p.CreationDate;'
    . 'if($d -is [string]){$d=[Management.ManagementDateTimeConverter]::ToDateTime($d)};'
    . '$ms=[DateTimeOffset]$d;'
    . '$delta=[math]::Abs($ms.ToUnixTimeMilliseconds()-[int64]' . $openedAtMs . ');'
    . 'if($p.Name -ieq "powershell.exe" -and $p.CommandLine -match "-EncodedCommand" -and $delta -lt 30000)'
    . '{Write-Output MATCH}else{Write-Output MISMATCH}';
  $pipes = [];
  $proc = @proc_open([$ps,'-NoProfile','-NonInteractive','-Command',$script]
    , [0 => ['file','NUL','r'], 1 => ['pipe','w'], 2 => ['pipe','w']]
    , $pipes, null, null, ['bypass_shell' => true]);
  if (!is_resource($proc)) return null;
  $out = stream_get_contents($pipes[1]);
  $err = stream_get_contents($pipes[2]);
  fclose($pipes[1]); fclose($pipes[2]);
  if (proc_close($proc) !== 0 || $out === false || trim((string) $err) !== '') return null;
  $result = trim($out);
  return $result === 'MATCH' ? true : ($result === 'MISSING' ? false : null);
}

function killProcessTree(int $pid): bool
{ $pipes = [];
  $proc = @proc_open(['taskkill.exe','/PID',(string) $pid,'/T','/F']
    , [0 => ['file','NUL','r'], 1 => ['pipe','w'], 2 => ['pipe','w']]
    , $pipes, null, null, ['bypass_shell' => true]);
  if (!is_resource($proc)) return false;
  $out = stream_get_contents($pipes[1]);
  $err = stream_get_contents($pipes[2]);
  fclose($pipes[1]); fclose($pipes[2]);
  $rc = proc_close($proc);
  return $rc === 0;
}

function killJob(SQLite3 $db, ?int $id): void
{ $job = inTransaction($db, function() use ($db,&$id): ?array
  { if ($id === null)
    { $current = getRow($db, "SELECT id FROM jobs WHERE state='RUN' LIMIT 1");
      $id = $current['id'] ?? null;
    }
    if ($id === null) return null;
    $job = getRow($db, "SELECT j.id,j.pid,j.state,j.attempt,r.id AS runId,t.processOpenedAtMs
        FROM jobs j JOIN runs r ON r.jobId=j.id AND r.attempt=j.attempt
        LEFT JOIN runTelemetry t ON t.runId=r.id WHERE j.id=:id", [':id'=>$id]);
    if ($job === null || $job['state'] !== 'RUN' || (int) ($job['pid'] ?? 0) <= 0) return null;
    putSql($db, "UPDATE jobs SET state='KILLING' WHERE id=:id AND state='RUN'", [':id'=>$id]);
    return $job;
  });
  if ($job === null)
  { echo 'Nessun job RUN con PID valido per #' . $id . PHP_EOL;
    return;
  }
  $pid = (int) $job['pid'];
  // Verifica prima di terminare l'albero, mai eseguire taskkill con PID incerto.
  $verified = verifyRelayPid($pid, (int) ($job['processOpenedAtMs'] ?? 0));
  $killed = $verified === true && killProcessTree($pid);
  // Dopo taskkill il relay deve essere assente; se incerto si conserva stato RUN.
  $absent = false;
  if ($killed)
  { for ($i = 0; $i < 30; $i++)
    { if (isProcessAlive($pid) === false) { $absent = true; break; }
      usleep(100000);
    }
  }
  inTransaction($db, function() use ($db,$job,$id,$pid,$killed,$absent): void
  { $current = getRow($db, 'SELECT state,attempt,pid FROM jobs WHERE id=:id', [':id'=>$id]);
    if (($current['state'] ?? null) !== 'KILLING' || (int) $current['attempt'] !== (int) $job['attempt']
      || (int) $current['pid'] !== $pid)
      throw new RuntimeException('Stato modificato durante --x; nessuna finalizzazione forzata.');
    if (!$absent)
    { putSql($db, "UPDATE jobs SET state='RUN' WHERE id=:id AND state='KILLING'", [':id'=>$id]);
      return;
    }
    $message = 'Albero processi terminato su richiesta tramite --x (taskkill /T /F).';
    putSql($db, "UPDATE jobs SET state='KILLED',endedAt=:at,exitCode=NULL,lastError=:msg WHERE id=:id AND state='KILLING'"
      , [':at'=>time(),':msg'=>$message,':id'=>$id]);
    putSql($db, 'UPDATE runs SET endedAt=:at,exitCode=NULL,lastError=:msg WHERE id=:id'
      , [':at'=>time(),':msg'=>$message,':id'=>(int) $job['runId']]);
    putSql($db, "UPDATE runTelemetry SET phase='KILLED',phaseAtMs=:at,lastBeatMs=:at WHERE runId=:id"
      , [':at'=>nowMs(),':id'=>(int) $job['runId']]);
  });
  if (!$absent)
  { traceEvent($db, 'WARN', 'job.kill_unconfirmed', ['id'=>$id,'runId'=>$job['runId']]
      , ['pid'=>$pid,'identity'=>$verified,'taskkill'=>$killed]);
    echo 'Kill non confermata: #' . $id . ' rimane RUN. Nessun PID non verificato e stato terminato.' . PHP_EOL;
    return;
  }
  traceEvent($db, 'WARN', 'job.killed', ['id'=>$id,'runId'=>$job['runId']]
    , ['pid'=>$pid,'attempt'=>$job['attempt']]);
  echo 'KILLED #' . $id . ' (albero PID ' . $pid . ').' . PHP_EOL;
}

// Risoluzione effettuata dal worker e NON all'accodamento.
// Confronta prima tutti i comandi Windows lungo cwd/PATH e soltanto dopo
// cerca un omonimo .php, ignorando .PHP in PATHEXT per la precedenza.
function commandLookupBases(string $program, string $cwd): array
{ $hasSlash = str_contains($program, '\\') || str_contains($program, '/');
  $absolute = preg_match('/^(?:[A-Za-z]:[\\\\\/]|[\\\\\/]{2})/', $program) === 1;
  if ($absolute) return [$program];
  if ($hasSlash) return [rtrim($cwd, '\\/') . DIRECTORY_SEPARATOR . $program];
  $bases = [rtrim($cwd, '\\/') . DIRECTORY_SEPARATOR . $program];
  foreach (explode(PATH_SEPARATOR, getenv('PATH') ?: '') as $directory)
  { $directory = trim(trim($directory), '"');
    if ($directory !== '') $bases[] = rtrim($directory, '\\/') . DIRECTORY_SEPARATOR . $program;
  }
  return array_values(array_unique($bases));
}

function findCommandFile(string $program, string $cwd, array $extensions = []): ?string
{ $hasExt = pathinfo($program, PATHINFO_EXTENSION) !== '';
  foreach (commandLookupBases($program, $cwd) as $base)
  { if (is_file($base)) return $base;
    if ($hasExt) continue;
    foreach ($extensions as $extension)
    { if (is_file($base . $extension)) return $base . $extension;
    }
  }
  return null;
}

function isCmdBuiltin(string $name): bool
{ if (str_contains($name, '\\') || str_contains($name, '/')
    || pathinfo($name, PATHINFO_EXTENSION) !== '') return false;
  return in_array(strtolower($name),
    ['assoc','break','call','cd','chdir','cls','color','copy','date','del','dir','echo'
    , 'endlocal','erase','exit','for','ftype','goto','if','md','mkdir','mklink','move'
    , 'path','pause','popd','prompt','pushd','rd','rem','ren','rename','rmdir'
    , 'set','setlocal','shift','start','time','title','type','ver','verify','vol']
    , true);
}

function resolveWindowsLaunch(array $args, string $cwd): array
{ $requested = $args[0];
  $ext = strtolower(pathinfo($requested, PATHINFO_EXTENSION));
  if ($ext === 'php')
  { $script = findCommandFile($requested, $cwd) ?? $requested;
    $launch = array_merge([PHP_BINARY, $script], array_slice($args, 1));
    return [$launch, ['bypass_shell' => true], showCommand($launch)];
  }
  if ($ext === '' && !isCmdBuiltin($requested))
  { $extensions = [];
    foreach (explode(';', getenv('PATHEXT') ?: '.COM;.EXE;.BAT;.CMD;.VBS;.VBE;.JS;.JSE;.WSF;.WSH;.MSC') as $item)
    { $item = trim($item);
      if ($item === '' || strcasecmp($item, '.PHP') === 0) continue;
      $extensions[] = $item;
    }
    $normal = findCommandFile($requested, $cwd, $extensions);
    if ($normal === null)
    { $script = findCommandFile($requested . '.php', $cwd);
      if ($script !== null)
      { $launch = array_merge([PHP_BINARY, $script], array_slice($args, 1));
        return [$launch, ['bypass_shell' => true], showCommand($launch)];
      }
    }
    $program = $normal ?? $requested;
  }
  else $program = findCommandFile($requested, $cwd) ?? $requested;
  $extension = strtolower(pathinfo($program, PATHINFO_EXTENSION));
  if ($extension === 'exe' || $extension === 'com')
  { $launch = array_merge([$program], array_slice($args, 1));
    return [$launch, ['bypass_shell' => true], showCommand($launch)];
  }
  // Batch e comandi interni mantengono la semantica storica di cmd.exe.
  $shell = getenv('ComSpec') ?: 'C:\\Windows\\System32\\cmd.exe';
  return ['"' . $shell . '" /D /S /C "' . showCommand($args) . '"'
    , ['bypass_shell' => true], showCommand($args)];
}

function makeLaunch(array $job): array
{ $args = json_decode($job['arguments'], true, 512, JSON_THROW_ON_ERROR);
  if (!is_array($args) || !$args || !is_string($args[0]))
    throw new RuntimeException('Argomenti accodati non validi.');
  if (PHP_OS_FAMILY !== 'Windows') return [showCommand($args), [], showCommand($args)];
  return resolveWindowsLaunch($args, $job['workDir']);
}

// Un solo evento per tentativo: la stessa riga di traceEvents e' consultabile
// da -o in sola lettura, senza modificare lo schema SQLite.
function saveResolvedCommand(SQLite3 $db, array $job, string $resolved, bool $php): void
{ putSql($db, 'INSERT INTO traceEvents(atMs,level,event,jobId,runId,workerPid,processPid,message,details)
    VALUES(:at,:level,:event,:job,:run,:worker,NULL,:message,:details)'
    , [':at' => nowMs(), ':level' => 'INFO', ':event' => 'job.command_resolved'
     , ':job' => (int) $job['id'], ':run' => (int) $job['runId']
     , ':worker' => getmypid(), ':message' => $resolved
     , ':details' => json_encode(['original' => $job['command'], 'php' => $php]
        , JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)]);
}

// Quote VC runtime per ProcessStartInfo.Arguments: i parametri del comando non sono interpretati.
function quoteWindowsArg(string $value): string
{ $result = '"';
  $slashes = 0;
  for ($index = 0, $length = strlen($value); $index < $length; $index++)
  { $char = $value[$index];
    if ($char === '\\')
    { $slashes++;
      continue;
    }
    if ($char === '"')
    { $result .= str_repeat('\\', $slashes * 2 + 1) . '"';
      $slashes = 0;
      continue;
    }
    $result .= str_repeat('\\', $slashes) . $char;
    $slashes = 0;
  }
  return $result . str_repeat('\\', $slashes * 2) . '"';
}

// cmd.exe interpreta /C e /K con regole proprie, non con il parser VC.
// Un unico argomento dopo /C o /K e' una istruzione shell gia composta.
// Argomenti separati: proteggere gli spazi, senza quotare ogni token.
function cmdRelayArguments(array $args): string
{ $prefix = [];
  foreach ($args as $i => $arg)
  { if (strcasecmp($arg, '/c') !== 0 && strcasecmp($arg, '/k') !== 0)
    { $prefix[] = $arg;
      continue;
    }
    $tail = array_slice($args, $i + 1);
    if (!$tail) return implode(' ', array_merge($prefix, [$arg]));
    $command = count($tail) === 1 ? $tail[0] : implode(' ', array_map(
      static function(string $token): string
      { if ($token === '' || (strpbrk($token, " \t") !== false && !str_contains($token, '"')))
          return '"' . $token . '"';
        return $token;
      }, $tail));
    // /S rimuove la coppia esterna, preservando le virgolette interne.
    if (!in_array('/s', array_map('strtolower', $prefix), true)) $prefix[] = '/S';
    return implode(' ', array_merge($prefix, [$arg])) . ' "' . $command . '"';
  }
  return implode(' ', $prefix);
}

// Tutti i comandi Windows, compresi batch CMD/BAT, usano il relay PowerShell.
// Per i batch il figlio del relay rimane cmd.exe /D /S /C (come in v4.7).
// Il relay copia i pipe nativi in parallelo, incapsula i bytes grezzi tra
// marcatori di inizio/fine e isola ogni output autonomo dell'host PowerShell.
// I marcatori finali seguono WaitForExit e il completamento di entrambe le copie.
// L'ack E:A su stdout e' emesso dopo il flush di stderr (fallback stderr vuoto).
function makeCaptureRelay(array $job, array|string $launch): ?array
{ if (PHP_OS_FAMILY !== 'Windows') return null;
  $args = json_decode($job['arguments'], true, 512, JSON_THROW_ON_ERROR);
  $powerShell = (getenv('SystemRoot') ?: 'C:\\Windows') . '\\System32\\WindowsPowerShell\\v1.0\\powershell.exe';
  if (!is_file($powerShell))
    throw new RuntimeException('Relay Windows non disponibile: PowerShell di sistema assente.');
  if (is_array($launch))
  { $file = $launch[0];
    $name = strtolower(basename(str_replace('\\', '/', $file)));
    $arguments = $name === 'cmd.exe' || $name === 'cmd'
      ? cmdRelayArguments(array_slice($launch, 1))
      : implode(' ', array_map('quoteWindowsArg', array_slice($launch, 1)));
  }
  else
  { $file = getenv('ComSpec') ?: 'C:\\Windows\\System32\\cmd.exe';
    $arguments = '/D /S /C "' . showCommand($args) . '"';
  }
  $relayToken = bin2hex(random_bytes(16));
  $payload = base64_encode(json_encode(
    ['file' => $file, 'arguments' => $arguments, 'cwd' => $job['workDir']
     , 'token' => $relayToken, 'tailMs' => cqRelayTailMs]
    , JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
  $script = <<<'POWERSHELL'
$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
$InformationPreference = 'SilentlyContinue'
$WarningPreference = 'SilentlyContinue'
$VerbosePreference = 'SilentlyContinue'
$DebugPreference = 'SilentlyContinue'
try {
  $request = ConvertFrom-Json ([Text.Encoding]::UTF8.GetString([Convert]::FromBase64String('PAYLOAD_PLACEHOLDER')))
  $start = New-Object System.Diagnostics.ProcessStartInfo
  $start.FileName = [string]$request.file
  $start.Arguments = [string]$request.arguments
  $start.WorkingDirectory = [string]$request.cwd
  $start.UseShellExecute = $false
  $start.RedirectStandardOutput = $true
  $start.RedirectStandardError = $true
  $start.CreateNoWindow = $true
  $child = New-Object System.Diagnostics.Process
  $child.StartInfo = $start
  # La classe IDLE e' ereditata dal processo figlio alla CreateProcess (Windows).
  # Il relay torna subito alla priorita' originale per non frenare la cattura dei pipe.
  $relayProcess = [System.Diagnostics.Process]::GetCurrentProcess()
  $relayPriority = $relayProcess.PriorityClass
  $relayProcess.PriorityClass = [System.Diagnostics.ProcessPriorityClass]::Idle
  try {
    if (-not $child.Start()) { throw 'Impossibile avviare il processo.' }
  } finally {
    try { $relayProcess.PriorityClass = $relayPriority } catch {}
  }
  $stdout = [Console]::OpenStandardOutput()
  $stderr = [Console]::OpenStandardError()
  $outBegin = [Text.Encoding]::ASCII.GetBytes("CQ52:$($request.token):O:B`n")
  $errBegin = [Text.Encoding]::ASCII.GetBytes("CQ52:$($request.token):E:B`n")
  $outEnd = [Text.Encoding]::ASCII.GetBytes("CQ52:$($request.token):E:A`n`0CQ52:$($request.token):O:E`n")
  $errEnd = [Text.Encoding]::ASCII.GetBytes("CQ52:$($request.token):E:E`n")
  $stdout.WriteByte(0)
  $stdout.Write($outBegin, 0, $outBegin.Length)
  $stderr.WriteByte(0)
  $stderr.Write($errBegin, 0, $errBegin.Length)
  $stdout.Flush()
  $stderr.Flush()
  $taskOut = $child.StandardOutput.BaseStream.CopyToAsync($stdout)
  $taskErr = $child.StandardError.BaseStream.CopyToAsync($stderr)
  $child.WaitForExit()
  [void]($taskOut.GetAwaiter().GetResult())
  [void]($taskErr.GetAwaiter().GetResult())
  $code = $child.ExitCode
  # La conferma su stdout si scrive solo DOPO il flush di stderr.
  # Consente al lettore di verificare stderr vuoto anche se Windows
  # notifica EOF prima che arrivi il suo marcatore sul socket.
  $stderr.WriteByte(0)
  $stderr.Write($errEnd, 0, $errEnd.Length)
  $stderr.Flush()
  $stdout.WriteByte(0)
  $stdout.Write($outEnd, 0, $outEnd.Length)
  $stdout.Flush()
  Start-Sleep -Milliseconds ([int]$request.tailMs)
  [Environment]::Exit($code)
} catch {
  try { [Console]::Error.WriteLine('CMDqat relay: ' + $_.Exception.Message) } catch {}
  Start-Sleep -Milliseconds 1800
  [Environment]::Exit(125)
}
POWERSHELL;
  $script = str_replace('PAYLOAD_PLACEHOLDER', $payload, $script);
  $encoded = base64_encode(iconv('UTF-8', 'UTF-16LE', $script));
  $relayLaunch = [$powerShell, '-NoLogo', '-NoProfile', '-NonInteractive'
    , '-EncodedCommand', $encoded];
  return [$relayLaunch, $relayToken];
}

// I due marcatori incapsulano solamente i bytes prodotti dal processo figlio.
// Il relay non salva gli output del motore PowerShell prima/dopo la cornice.
// I buffer conservano le code necessarie se i marcatori sono spezzati tra letture.
function unpackRelayStream(string $data, string $begin, string $end, array &$state): string
{ if ($state['complete'])
  { $state['outside'] += strlen($data);
    return '';
  }
  $state['pending'] .= $data;
  if (!$state['started'])
  { $position = strpos($state['pending'], $begin);
    if ($position === false)
    { $keep = strlen($begin) - 1;
      $discard = max(0, strlen($state['pending']) - $keep);
      $state['outside'] += $discard;
      if (strlen($state['sample']) < 256)
        $state['sample'] .= substr($state['pending'], 0, min($discard, 256 - strlen($state['sample'])));
      $state['pending'] = substr($state['pending'], $discard);
      return '';
    }
    $state['outside'] += $position;
    if (strlen($state['sample']) < 256)
      $state['sample'] .= substr($state['pending'], 0, min($position, 256 - strlen($state['sample'])));
    $state['pending'] = substr($state['pending'], $position + strlen($begin));
    $state['started'] = true;
  }
  $position = strpos($state['pending'], $end);
  if ($position !== false)
  { $state['complete'] = true;
    $result = substr($state['pending'], 0, $position);
    $state['outside'] += strlen($state['pending']) - $position - strlen($end);
    $state['pending'] = '';
    return $result;
  }
  // Trattenere solo un suffisso che possa essere il prefisso del marcatore.
  // La vecchia finestra fissa (85 byte stdout, 42 stderr) ritardava gli
  // output brevi, come gli aggiornamenti di progresso di MENCODER.
  $pendingLength = strlen($state['pending']);
  $maxOverlap = min($pendingLength, strlen($end) - 1);
  $overlap = 0;
  for ($length = $maxOverlap; $length > 0; --$length)
  { if (substr_compare($state['pending'], $end, -$length, $length) === 0)
    { $overlap = $length;
      break;
    }
  }
  $safe = $pendingLength - $overlap;
  if ($safe <= 0) return '';
  $result = substr($state['pending'], 0, $safe);
  $state['pending'] = substr($state['pending'], $safe);
  return $result;
}

// A EOF i residui vengono salvati solo se e stata riconosciuta la cornice.
// Mancando il marcatore finale, si conserva l'output utile ma si segnala il rischio.
function finishRelayStream(SQLite3 $db, array $job, string $channel, array &$state
  , array &$buffers, int &$stored, array &$warnings, ?int &$lastOutput): void
{ if ($state['closed']) return;
  $state['closed'] = true;
  if ($state['pending'] !== '')
  { if ($state['started'] && !$state['complete'])
    { recordOutput($buffers, $channel, $state['pending'], $stored);
      $lastOutput = nowMs();
    }
    else $state['outside'] += strlen($state['pending']);
    $state['pending'] = '';
  }
  if (!$state['started'])
  { $error = $channel . ': marcatore iniziale relay assente';
    if ($state['sample'] !== '')
      $error .= '; output host: ' . substr(trim(preg_replace('/\s+/', ' ', $state['sample'])), 0, 160);
    if (!in_array($error, $warnings, true)) $warnings[] = $error;
  }
  // La validazione del marcatore finale avviene dopo EOF su entrambi i canali:
  // stdout contiene la conferma che il relay ha gia scaricato stderr.
  if ($state['outside'] > 0)
    traceEvent($db, 'DEBUG', 'stream.relay_host_discarded', $job
      , ['channel' => $channel, 'bytes' => $state['outside']]);
}

function validateRelayMarkers(SQLite3 $db, array $job, array $states
  , array $stored, array &$warnings): void
{ foreach (['stdout','stderr'] as $channel)
  { if ($states[$channel]['complete']) continue;
    // Recupero sicuro dei falsi allarmi: stderr realmente vuoto e
    // conferma E:A ricevuta via stdout dopo CopyToAsync, WaitForExit e Flush.
    if ($channel === 'stderr' && $states['stderr']['started']
      && $states['stdout']['complete'] && $stored['stderr'] === 0)
    { traceEvent($db, 'INFO', 'stream.stderr_confirmed_by_stdout', $job
        , ['stderrBytes' => 0, 'stdoutControlAck' => true]);
      continue;
    }
    $error = $channel . ': marcatore finale relay assente; output potenzialmente incompleto';
    if (!in_array($error, $warnings, true)) $warnings[] = $error;
  }
}

function claimWorker(SQLite3 $db, string $token): bool
{ return inTransaction($db, function() use ($db, $token): bool
  { $runner = getRunner($db);
    if ($runner['token'] !== null)
    { if (!isStale($runner)) return false;
      $workerAlive = isProcessAlive((int) ($runner['workerPid'] ?? 0));
      if ($workerAlive !== false) return false;
      $runs = $db->query("SELECT id,pid,attempt,state FROM jobs WHERE state IN ('RUN','KILLING')");
      $orphans = [];
      while ($run = $runs->fetchArray(SQLITE3_ASSOC))
      { $alive = isProcessAlive((int) ($run['pid'] ?? 0));
        if ($alive !== false)
        { $runs->finalize();
          return false; // vivo o incerto: non avviare altro
        }
        $orphans[] = $run;
      }
      $runs->finalize();
      foreach ($orphans as $run)
      { $now = time();
        $observed = getRow($db, 'SELECT t.observedExitCode,t.phase FROM runTelemetry t
          JOIN runs r ON r.id=t.runId WHERE r.jobId=:id AND r.attempt=:attempt'
          , [':id' => (int) $run['id'], ':attempt' => (int) $run['attempt']]);
        $exitCode = $observed['observedExitCode'] ?? null;
        $message = $run['state'] === 'KILLING'
          ? 'Terminazione richiesta ma non confermata; processi assenti, esito non determinabile.'
          : ($exitCode === null
            ? 'Worker interrotto; PID assente. Exit code non osservato.'
            : 'Worker interrotto; PID assente. Exit code osservato prima del crash; finalizzazione incompleta.');
        putSql($db, "UPDATE jobs SET state='DONE',endedAt=:now,exitCode=:code,lastError=:err
          WHERE id=:id AND state IN ('RUN','KILLING')", [':now' => $now, ':code' => $exitCode
          , ':err' => $message, ':id' => (int) $run['id']]);
        putSql($db, 'UPDATE runs SET endedAt=:now,exitCode=:code,lastError=:err WHERE jobId=:id AND attempt=:attempt'
          , [':now' => $now, ':code' => $exitCode, ':err' => $message
           , ':id' => (int) $run['id'], ':attempt' => (int) $run['attempt']]);
        traceEvent($db, 'WARN', 'job.orphan_recovered', ['id' => $run['id']]
          , ['pid' => $run['pid'], 'attempt' => $run['attempt']
           , 'observedExitCode' => $exitCode, 'phase' => $observed['phase'] ?? null], $message);
      }
      putSql($db, 'UPDATE runner SET token=NULL,workerPid=NULL,beatAt=NULL WHERE id=1');
    }
    if (hasRunning($db) || isPaused($db)) return false;
    if (getRow($db, "SELECT id FROM jobs WHERE state IN ('F1ST','WAIT','LAST') LIMIT 1") === null) return false;
    putSql($db, 'UPDATE runner SET token=:token,workerPid=:pid,beatAt=:now WHERE id=1'
      , [':token' => $token, ':pid' => getmypid(), ':now' => time()]);
    return true;
  });
}

function claimJob(SQLite3 $db, string $token): ?array
{ return inTransaction($db, function() use ($db, $token): ?array
  { if ((getRunner($db)['token'] ?? null) !== $token) return null;
    if (isPaused($db))
    { putSql($db, 'UPDATE runner SET token=NULL,workerPid=NULL,beatAt=NULL WHERE id=1 AND token=:token'
        , [':token' => $token]);
      return null;
    }
    $job = getRow($db, "SELECT id,command,arguments,workDir,attempt FROM jobs
      WHERE state IN ('F1ST','WAIT','LAST') ORDER BY CASE state WHEN 'F1ST' THEN 0 WHEN 'WAIT' THEN 1 ELSE 2 END,queuedAt,id LIMIT 1");
    if ($job === null)
    { putSql($db, 'UPDATE runner SET token=NULL,workerPid=NULL,beatAt=NULL WHERE id=1 AND token=:token'
        , [':token' => $token]);
      return null;
    }
    $now = time();
    $attempt = (int) $job['attempt'] + 1;
    putSql($db, "UPDATE jobs SET state='RUN',startedAt=:now,endedAt=NULL,pid=NULL,
      exitCode=NULL,attempt=:try,lastError=NULL WHERE id=:id"
      , [':now' => $now, ':try' => $attempt, ':id' => (int) $job['id']]);
    putSql($db, 'INSERT INTO runs(jobId,attempt,startedAt) VALUES(:id,:try,:now)'
      , [':id' => (int) $job['id'], ':try' => $attempt, ':now' => $now]);
    $job['runId'] = (int) $db->lastInsertRowID();
    $job['attempt'] = $attempt;
    putSql($db, 'INSERT INTO runTelemetry(runId,phase,phaseAtMs,lastBeatMs)
      VALUES(:run,:phase,:at,:at)'
      , [':run' => $job['runId'], ':phase' => 'CLAIMED', ':at' => nowMs()]);
    putSql($db, 'UPDATE runner SET beatAt=:now WHERE id=1 AND token=:token'
      , [':now' => $now, ':token' => $token]);
    return $job;
  });
}

function pulseWorker(SQLite3 $db, string $token): void
{ putSql($db, 'UPDATE runner SET beatAt=:now WHERE id=1 AND token=:token'
    , [':now' => time(), ':token' => $token]);
}

function registerPid(SQLite3 $db, array $job, string $token, int $pid): void
{ inTransaction($db, function() use ($db, $job, $token, $pid): void
  { if ((getRunner($db)['token'] ?? null) !== $token) throw new RuntimeException('Worker ownership persa.');
    putSql($db, "UPDATE jobs SET pid=:pid WHERE id=:id AND state='RUN'"
      , [':pid' => $pid, ':id' => (int) $job['id']]);
    putSql($db, 'UPDATE runs SET pid=:pid WHERE id=:id'
      , [':pid' => $pid, ':id' => (int) $job['runId']]);
  });
}

// Le due pipe vengono lette subito; solo la persistenza viene differita.
// stored e' il totale accettato (compresi i dati ancora nel buffer RAM).
function recordOutput(array &$buffers, string $channel, string $data, int &$stored): void
{ $count = strlen($data);
  if ($count === 0) return;
  $keep = max(0, min($count, cqMaxOutput - $stored));
  $buffers[$channel]['bytes'] += $count;
  if ($keep > 0)
  { $buffers[$channel]['data'] .= substr($data, 0, $keep);
    $buffers[$channel]['stored'] += $keep;
  }
  if ($keep < $count) $buffers[$channel]['truncated'] = true;
  $stored += $keep;
}

function bufferedOutputBytes(array $buffers): int
{ return strlen($buffers['stdout']['data']) + strlen($buffers['stderr']['data']);
}

// Output e heartbeat nella stessa transazione. I buffer sono azzerati solo
// dopo COMMIT riuscito; un lock SQLite non provoca scarto silenzioso.
function flushCapturedOutput(SQLite3 $db, array $job, string $token, array &$buffers
  , int $cycles, ?int $lastOutput, ?bool $running, ?int $exitCode, bool $heartbeat): void
{ $dirty = $buffers['stdout']['bytes'] > 0 || $buffers['stderr']['bytes'] > 0;
  if (!$dirty && !$heartbeat) return;
  inTransaction($db, function() use ($db, $job, $token, $buffers, $cycles
    , $lastOutput, $running, $exitCode, $heartbeat): void
  { foreach (['stdout','stderr'] as $channel)
    { $chunk = $buffers[$channel];
      if ($chunk['bytes'] === 0) continue;
      if ($chunk['data'] !== '')
        putSql($db, 'INSERT INTO outputChunks(runId,channel,data) VALUES(:run,:channel,:data)'
          , [':run' => (int) $job['runId'], ':channel' => $channel, ':data' => $chunk['data']]
          , [':data']);
      $bytes = $channel . 'Bytes';
      $written = $channel . 'Stored';
      $truncated = $channel . 'Truncated';
      putSql($db, "UPDATE runs SET $bytes=$bytes+:n, $written=$written+:keep,
        $truncated=CASE WHEN :cut=1 THEN 1 ELSE $truncated END WHERE id=:id"
        , [':n' => $chunk['bytes'], ':keep' => $chunk['stored']
         , ':cut' => $chunk['truncated'] ? 1 : 0, ':id' => (int) $job['runId']]);
    }
    if ($heartbeat)
    { putSql($db, 'UPDATE runner SET beatAt=:now WHERE id=1 AND token=:token'
        , [':now' => time(), ':token' => $token]);
      putSql($db, 'UPDATE runTelemetry SET lastBeatMs=:at,
        lastOutputMs=COALESCE(:out,lastOutputMs),selectCycles=:cycles,
        procRunning=:running,observedExitCode=COALESCE(:code,observedExitCode),
        exitObservedAtMs=CASE WHEN :code IS NULL THEN exitObservedAtMs
          ELSE COALESCE(exitObservedAtMs,:at) END WHERE runId=:run'
        , [':at' => nowMs(), ':out' => $lastOutput, ':cycles' => $cycles
         , ':running' => $running === null ? null : ($running ? 1 : 0)
         , ':code' => $exitCode, ':run' => (int) $job['runId']]);
    }
  });
  foreach (['stdout','stderr'] as $channel)
  { $buffers[$channel] = ['data' => '', 'bytes' => 0, 'stored' => 0, 'truncated' => false];
  }
}

function readCapturedStream($stream, ?array &$warning): string|false
{ // La warning reale di fread viene catturata senza affidarsi a error_get_last() obsoleto.
  $warning = null;
  set_error_handler(function(int $severity, string $message) use (&$warning): bool
  { $warning = ['severity' => $severity, 'message' => $message];
    return true;
  });
  try
  { return fread($stream, cqChunkBytes);
  }
  finally
  { restore_error_handler();
  }
}

function compactProcessStatus(array $status): array
{ if (isset($status['command']) && str_contains($status['command'], '-EncodedCommand'))
    $status['command'] = 'PowerShell CMDqat relay (-EncodedCommand nascosto)';
  return $status;
}

function observeProcess(SQLite3 $db, array $job, $process, int $pid, int $cycles
  , ?int $lastOutput, ?int &$knownExit, bool &$exitObserved): bool
{ $status = proc_get_status($process);
  if ($status === false) throw new RuntimeException('proc_get_status fallita.');
  $running = (bool) $status['running'];
  if (!$running && !$exitObserved)
  { $exitObserved = true;
    $candidate = (int) ($status['exitcode'] ?? -1);
    if ($candidate >= 0) $knownExit = $candidate;
    updateRunObservation($db, $job, $cycles, $lastOutput, false, $knownExit);
    traceEvent($db, 'INFO', 'process.exit_observed', $job
      , ['pid' => $pid, 'status' => compactProcessStatus($status), 'knownExitCode' => $knownExit]);
  }
  return $running;
}

function executeJob(SQLite3 $db, array $job, string $token): array
{ markPhase($db, $job, 'LAUNCH_PREPARE');
  [$launch, $options, $resolved] = makeLaunch($job);
  saveResolvedCommand($db, $job, $resolved, is_array($launch) && $launch[0] === PHP_BINARY);
  $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
  // Anche i batch usano il relay: il figlio cmd.exe mantiene le stesse opzioni
  // di lancio, mentre i suoi pipe nativi sono copiati in parallelo su socket.
  // Nessun file temporaneo; stdout/stderr separati e memorizzati solo in SQLite.
  $relay = makeCaptureRelay($job, $launch);
  $actualLaunch = $relay === null ? $launch : $relay[0];
  $relayToken = $relay === null ? null : $relay[1];
  $relayMarkers = $relayToken === null ? [] :
    ['stdout' => ['begin' => "\0CQ52:" . $relayToken . ":O:B\n"
      , 'end' => "\0CQ52:" . $relayToken . ":E:A\n\0CQ52:" . $relayToken . ":O:E\n"]
     , 'stderr' => ['begin' => "\0CQ52:" . $relayToken . ":E:B\n"
      , 'end' => "\0CQ52:" . $relayToken . ":E:E\n"]];
  $relayState = ['stdout' => ['pending' => '', 'started' => false, 'complete' => false
      , 'outside' => 0, 'sample' => '', 'closed' => false]
    , 'stderr' => ['pending' => '', 'started' => false, 'complete' => false
      , 'outside' => 0, 'sample' => '', 'closed' => false]];
  $descriptors = [0 => ['file', $null, 'r'], 1 => ['socket', 'w'], 2 => ['socket', 'w']];
  $pipes = [];
  traceEvent($db, 'INFO', 'process.open_begin', $job
    , ['launchType' => is_array($launch) ? 'argv' : 'shell'
     , 'launch' => $launch, 'cwd' => $job['workDir'], 'options' => $options
     , 'captureTransport' => $relay === null ? 'socket-select' : 'socket-relay'
     , 'relay' => $relay !== null, 'relayPidMeaning' => $relay === null ? 'process' : 'powershell'
     , 'jobPriority' => PHP_OS_FAMILY === 'Windows' ? 'IDLE_PRIORITY_CLASS' : 'system-default']);
  $process = @proc_open($actualLaunch, $descriptors, $pipes, $job['workDir'], null, $options);
  if (!is_resource($process))
  { $failure = error_get_last();
    traceEvent($db, 'ERROR', 'process.open_failed', $job, ['phpError' => $failure]);
    return [null, 'Impossibile avviare il processo: ' . ($failure['message'] ?? 'errore non disponibile')];
  }
  $status = proc_get_status($process);
  $pid = (int) ($status['pid'] ?? 0);
  traceEvent($db, 'INFO', 'process.opened', $job
    , ['pid' => $pid, 'status' => compactProcessStatus($status)]);
  registerPid($db, $job, $token, $pid);
  putSql($db, 'UPDATE runTelemetry SET processOpenedAtMs=:now WHERE runId=:id'
    , [':now' => nowMs(), ':id' => (int) $job['runId']]);
  foreach ($pipes as $pipe) stream_set_blocking($pipe, false);
  $channels = [1 => 'stdout', 2 => 'stderr'];
  $stored = ['stdout' => 0, 'stderr' => 0];
  $buffers = [
    'stdout' => ['data' => '', 'bytes' => 0, 'stored' => 0, 'truncated' => false],
    'stderr' => ['data' => '', 'bytes' => 0, 'stored' => 0, 'truncated' => false]
  ];
  $lastFlushMs = nowMs();
  $readFailures = [1 => 0, 2 => 0];
  $selectFailures = 0;
  $drainStarted = null;
  $captureWarnings = [];
  $lastBeat = 0;
  $lastTrace = 0;
  $lastOutput = null;
  $cycles = 0;
  $knownExit = null;
  $exitObserved = false;
  $running = true;
  markPhase($db, $job, 'CAPTURE', ['pid' => $pid, 'streams' => array_keys($pipes)]);
  try
  { while ($pipes)
    { $read = array_values($pipes);
      $write = null;
      $except = null;
      error_clear_last();
      // Le socket consentono stream_select() anche su Windows; non leggere pipe vuote.
      $selected = @stream_select($read, $write, $except, 0, 250000);
      $cycles++;
      if ($selected === false)
      { $error = error_get_last();
        $running = observeProcess($db, $job, $process, $pid, $cycles
          , $lastOutput, $knownExit, $exitObserved);
        if (!$running)
        { // Un errore temporaneo dopo l'exit non deve troncare subito i due flussi.
          $drainStarted ??= microtime(true);
          if ($selectFailures === 0)
            traceEvent($db, 'WARN', 'stream.select_retry_after_exit', $job
              , ['pid' => $pid, 'openStreams' => array_keys($pipes), 'phpError' => $error
               , 'observedExitCode' => $knownExit]);
          $selectFailures++;
          if (microtime(true) - $drainStarted >= cqExitDrainSeconds)
          { $captureWarnings[] = 'stream_select fallita dopo la terminazione; flussi residui potenzialmente incompleti';
            traceEvent($db, 'WARN', 'stream.select_failed_after_exit', $job
              , ['pid' => $pid, 'openStreams' => array_keys($pipes), 'phpError' => $error
               , 'observedExitCode' => $knownExit, 'attempts' => $selectFailures]);
            break;
          }
          usleep(100000);
          continue;
        }
        $drainStarted = null;
        $selectFailures++;
        if ($selectFailures === 1 || $selectFailures % 10 === 0)
          traceEvent($db, 'WARN', 'stream.select_retry', $job
            , ['pid' => $pid, 'failures' => $selectFailures, 'phpError' => $error]);
        if ($selectFailures >= cqStreamRetries)
          throw new RuntimeException('stream_select ripetutamente fallita con processo attivo: '
            . ($error['message'] ?? 'errore sconosciuto'));
        usleep(100000);
      }
      else
      { $selectFailures = 0;
        foreach ($read as $stream)
        { $which = array_search($stream, $pipes, true);
          if ($which === false) continue;
          $warning = null;
          $data = readCapturedStream($stream, $warning);
          if ($data === false)
          { $meta = @stream_get_meta_data($stream);
            $eof = feof($stream);
            $running = observeProcess($db, $job, $process, $pid, $cycles
              , $lastOutput, $knownExit, $exitObserved);
            if ($eof && $warning === null)
            { // Lato lettura chiuso normalmente: fread(false) non equivale a dati persi.
              if ($relayToken !== null)
                finishRelayStream($db, $job, $channels[$which], $relayState[$channels[$which]]
                  , $buffers, $stored[$channels[$which]], $captureWarnings, $lastOutput);
              traceEvent($db, 'INFO', 'stream.eof', $job
                , ['pid' => $pid, 'channel' => $channels[$which], 'eofAfterReadFalse' => true
                 , 'stored' => $stored[$channels[$which]], 'cycles' => $cycles]);
              fclose($stream);
              unset($pipes[$which]);
              continue;
            }
            $readFailures[$which]++;
            $details = ['pid' => $pid, 'channel' => $channels[$which]
              , 'failures' => $readFailures[$which], 'processRunning' => $running
              , 'observedExitCode' => $knownExit, 'eof' => $eof
              , 'streamMeta' => $meta, 'phpWarning' => $warning];
            if (!$running && !$eof)
            { // Non assumere immediatamente EOF: alcuni socket Windows possono
              // avere dati residui dopo l'exit; ritenta per un intervallo breve.
              $drainStarted ??= microtime(true);
              if (microtime(true) - $drainStarted < cqExitDrainSeconds)
              { if ($readFailures[$which] === 1)
                  traceEvent($db, 'WARN', 'stream.read_retry_after_exit', $job, $details);
                usleep(100000);
                continue;
              }
            }
            if (!$running || $eof)
            { if ($relayToken !== null)
                finishRelayStream($db, $job, $channels[$which], $relayState[$channels[$which]]
                  , $buffers, $stored[$channels[$which]], $captureWarnings, $lastOutput);
              $captureWarnings[] = $channels[$which]
                . ': lettura fallita alla chiusura; output potenzialmente incompleto';
              traceEvent($db, 'WARN', 'stream.read_failed_at_close', $job, $details);
              fclose($stream);
              unset($pipes[$which]);
              continue;
            }
            if ($readFailures[$which] === 1 || $readFailures[$which] % 10 === 0)
              traceEvent($db, 'WARN', 'stream.read_retry', $job, $details);
            if ($readFailures[$which] >= cqStreamRetries)
              throw new RuntimeException('fread ' . $channels[$which]
                . ' ripetutamente fallita con processo attivo: '
                . ($warning['message'] ?? 'errore sconosciuto'));
            usleep(100000);
            continue;
          }
          $readFailures[$which] = 0;
          $relayJustCompleted = false;
          if ($relayToken !== null && $data !== '')
          { $channel = $channels[$which];
            $wasComplete = $relayState[$channel]['complete'];
            $data = unpackRelayStream($data, $relayMarkers[$channel]['begin']
              , $relayMarkers[$channel]['end'], $relayState[$channel]);
            $relayJustCompleted = !$wasComplete && $relayState[$channel]['complete'];
          }
          if ($data !== '')
          { recordOutput($buffers, $channels[$which], $data, $stored[$channels[$which]]);
            $lastOutput = nowMs();
          }
          if ($relayJustCompleted)
            traceEvent($db, 'INFO', 'stream.relay_complete', $job
              , ['pid' => $pid, 'channel' => $channel, 'stored' => $stored[$channel]]);
          if (feof($stream))
          { if ($relayToken !== null)
              finishRelayStream($db, $job, $channels[$which], $relayState[$channels[$which]]
                , $buffers, $stored[$channels[$which]], $captureWarnings, $lastOutput);
            traceEvent($db, 'INFO', 'stream.eof', $job
              , ['pid' => $pid, 'channel' => $channels[$which]
               , 'stored' => $stored[$channels[$which]], 'cycles' => $cycles]);
            fclose($stream);
            unset($pipes[$which]);
          }
        }
      }
      $now = time();
      $nowTicks = nowMs();
      $heartbeat = $now - $lastBeat >= cqHeartbeatSeconds;
      $pendingBytes = bufferedOutputBytes($buffers);
      if ($heartbeat || $pendingBytes >= cqOutputFlushBytes
        || $pendingBytes > 0 && $nowTicks - $lastFlushMs >= cqOutputFlushMs
        || $buffers['stdout']['bytes'] + $buffers['stderr']['bytes'] > 0
          && $pendingBytes === 0 && $nowTicks - $lastFlushMs >= cqOutputFlushMs)
      { flushCapturedOutput($db, $job, $token, $buffers, $cycles
          , $lastOutput, $running, $knownExit, $heartbeat);
        $lastFlushMs = nowMs();
        if ($heartbeat) $lastBeat = $now;
      }
      if ($now - $lastTrace >= cqTraceSeconds)
      { $row = getRow($db, 'SELECT stdoutBytes,stderrBytes,stdoutStored,stderrStored FROM runs WHERE id=:id'
          , [':id' => (int) $job['runId']]);
        traceEvent($db, 'DEBUG', 'capture.snapshot', $job
          , ['cycles' => $cycles, 'running' => $running, 'exitCodeObserved' => $knownExit
           , 'lastOutputMs' => $lastOutput, 'bytes' => $row]);
        $lastTrace = $now;
      }
      $running = observeProcess($db, $job, $process, $pid, $cycles
        , $lastOutput, $knownExit, $exitObserved);
    }
  }
  catch (Throwable $error)
  { try
    { flushCapturedOutput($db, $job, $token, $buffers, $cycles
        , $lastOutput, $running, $knownExit, false);
    }
    catch (Throwable $ignored)
    {}
    traceEvent($db, 'ERROR', 'capture.exception', $job
      , ['pid' => $pid, 'cycles' => $cycles, 'knownExitCode' => $knownExit
       , 'openStreams' => array_keys($pipes)], $error->getMessage());
    throw $error; // Errore con processo attivo: rimane fail-closed, senza rilancio automatico.
  }
  finally
  { foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
  }
  if ($relayToken !== null)
  { foreach (['stdout','stderr'] as $channel)
      finishRelayStream($db, $job, $channel, $relayState[$channel]
          , $buffers, $stored[$channel], $captureWarnings, $lastOutput);
  }
  if ($relayToken !== null)
    validateRelayMarkers($db, $job, $relayState, $stored, $captureWarnings);
  // La conclusione di un processo forza sempre il COMMIT di ogni byte residuo.
  flushCapturedOutput($db, $job, $token, $buffers, $cycles
    , $lastOutput, $running, $knownExit, true);
  markPhase($db, $job, 'STREAMS_CLOSED'
    , ['pid' => $pid, 'cycles' => $cycles, 'warnings' => $captureWarnings]);
  // Se gli stream si chiudono prima del processo, mantieni heartbeat fino all'exit.
  if ($running)
  { markPhase($db, $job, 'WAIT_PROCESS_EXIT', ['pid' => $pid]);
    while ($running)
    { usleep(250000);
      $running = observeProcess($db, $job, $process, $pid, $cycles
        , $lastOutput, $knownExit, $exitObserved);
      $now = time();
      if ($now - $lastBeat >= cqHeartbeatSeconds)
      { flushCapturedOutput($db, $job, $token, $buffers, $cycles
          , $lastOutput, $running, $knownExit, true);
        $lastBeat = $now;
      }
      if ($now - $lastTrace >= cqTraceSeconds)
      { traceEvent($db, 'DEBUG', 'process.wait_snapshot', $job
          , ['pid' => $pid, 'running' => $running, 'observedExitCode' => $knownExit]);
        $lastTrace = $now;
      }
    }
  }
  putSql($db, 'UPDATE runTelemetry SET procCloseStartedAtMs=:at WHERE runId=:run'
    , [':at' => nowMs(), ':run' => (int) $job['runId']]);
  markPhase($db, $job, 'PROC_CLOSE', ['pid' => $pid, 'observedExitCode' => $knownExit]);
  try
  { $code = proc_close($process);
  }
  catch (Throwable $error)
  { if ($knownExit === null) throw $error;
    $captureWarnings[] = 'proc_close fallita dopo exit code osservato';
    traceEvent($db, 'WARN', 'process.close_exception', $job
      , ['pid' => $pid, 'observedExitCode' => $knownExit], $error->getMessage());
    $code = -1;
  }
  putSql($db, 'UPDATE runTelemetry SET procCloseEndedAtMs=:at,closeResult=:code WHERE runId=:run'
    , [':at' => nowMs(), ':code' => $code, ':run' => (int) $job['runId']]);
  traceEvent($db, 'INFO', 'process.closed', $job
    , ['pid' => $pid, 'procClose' => $code, 'observedExitCode' => $knownExit
     , 'captureWarnings' => $captureWarnings]);
  if ($knownExit !== null && $knownExit >= 0) $code = $knownExit;
  $message = $captureWarnings ? implode('; ', $captureWarnings) : null;
  return [$code >= 0 ? $code : null, $message];
}

function finishJob(SQLite3 $db, array $job, string $token, ?int $code, ?string $message): void
{ markPhase($db, $job, 'FINALIZE_BEGIN', ['exitCode' => $code, 'message' => $message]);
  // Il comando --x ha priorita sulla finalizzazione: attende il completamento della kill.
  for ($i = 0; $i < 300; $i++)
  { $current = getRow($db, 'SELECT state FROM jobs WHERE id=:id', [':id' => (int) $job['id']]);
    if (($current['state'] ?? null) !== 'KILLING') break;
    usleep(100000);
  }
  inTransaction($db, function() use ($db, $job, $token, $code, $message): void
  { if ((getRunner($db)['token'] ?? null) !== $token) throw new RuntimeException('Worker ownership persa.');
    $current = getRow($db, 'SELECT state FROM jobs WHERE id=:id', [':id' => (int) $job['id']]);
    if (($current['state'] ?? null) === 'KILLING')
      throw new RuntimeException('Kill ancora in corso: sospesa la finalizzazione (fail-closed).');
    if (($current['state'] ?? null) === 'KILLED')
    { putSql($db, 'UPDATE runner SET beatAt=:now WHERE id=1 AND token=:token'
        , [':now' => time(), ':token' => $token]);
      putSql($db, "UPDATE runTelemetry SET phase='KILLED',phaseAtMs=:at,lastBeatMs=:at WHERE runId=:run"
        , [':at' => nowMs(), ':run' => (int) $job['runId']]);
      return;
    }
    if (($current['state'] ?? null) !== 'RUN')
      throw new RuntimeException('Stato inatteso durante finalizzazione.');
    $now = time();
    putSql($db, "UPDATE jobs SET state='DONE',endedAt=:now,exitCode=:code,lastError=:err WHERE id=:id AND state='RUN'"
      , [':now' => $now, ':code' => $code, ':err' => $message, ':id' => (int) $job['id']]);
    putSql($db, 'UPDATE runs SET endedAt=:now,exitCode=:code,lastError=:err WHERE id=:id'
      , [':now' => $now, ':code' => $code, ':err' => $message, ':id' => (int) $job['runId']]);
    putSql($db, 'UPDATE runner SET beatAt=:now WHERE id=1 AND token=:token'
      , [':now' => $now, ':token' => $token]);
    putSql($db, "UPDATE runTelemetry SET phase='DONE',phaseAtMs=:at,lastBeatMs=:at WHERE runId=:run"
      , [':at' => nowMs(), ':run' => (int) $job['runId']]);
  });
  $final = getRow($db, 'SELECT state FROM jobs WHERE id=:id', [':id' => (int) $job['id']]);
  traceEvent($db, 'INFO', ($final['state'] ?? '') === 'KILLED' ? 'job.killed_finalized' : 'job.done'
    , $job, ['exitCode' => $code, 'message' => $message]);
}

function runWorker(SQLite3 $db): void
{ $token = bin2hex(random_bytes(16));
  if (!claimWorker($db, $token)) return;
  registerWorkerDiagnostics($db, $token);
  putSql($db, 'INSERT INTO workerSessions(token,workerPid,startedAtMs,phpVersion,phpBinary,os)
    VALUES(:token,:pid,:now,:php,:bin,:os)'
    , [':token' => $token, ':pid' => getmypid(), ':now' => nowMs()
     , ':php' => PHP_VERSION, ':bin' => PHP_BINARY, ':os' => PHP_OS_FAMILY]);
  traceEvent($db, 'INFO', 'worker.claimed', null, ['pid' => getmypid()
    , 'php' => PHP_VERSION, 'phpBinary' => PHP_BINARY, 'os' => PHP_OS
    , 'memoryLimit' => ini_get('memory_limit'), 'script' => __FILE__]);
  try
  { while (($job = claimJob($db, $token)) !== null)
    { $GLOBALS['cqWorkerContext']['job'] = $job;
      $GLOBALS['cqWorkerContext']['phase'] = 'CLAIMED';
      traceEvent($db, 'INFO', 'job.claimed', $job
        , ['attempt' => $job['attempt'], 'workDir' => $job['workDir']]);
      try
      { [$code, $message] = executeJob($db, $job, $token);
        finishJob($db, $job, $token, $code, $message);
      }
      catch (Throwable $error)
      { markFailure($db, $job, $error, $GLOBALS['cqWorkerContext']['phase'] ?? 'UNKNOWN');
        // Fail-closed. Se il figlio e ancora vivo, impedire qualsiasi secondo avvio.
        // Se non e vivo, il prossimo worker potra recuperare l'esecuzione.
        throw $error;
      }
      $GLOBALS['cqWorkerContext']['job'] = null;
    }
    traceEvent($db, 'INFO', 'worker.queue_empty');
    putSql($db, 'UPDATE workerSessions SET endedAtMs=:now,exitReason=:reason WHERE token=:token'
      , [':now' => nowMs(), ':reason' => 'queue_empty', ':token' => $token]);
    $GLOBALS['cqWorkerContext']['normal'] = true;
  }
  catch (Throwable $error)
  { traceEvent($db, 'ERROR', 'worker.aborted', $GLOBALS['cqWorkerContext']['job'] ?? null
      , ['exception' => get_class($error), 'phase' => $GLOBALS['cqWorkerContext']['phase'] ?? null
       , 'stack' => substr($error->getTraceAsString(), 0, 24000)], $error->getMessage());
    throw $error;
  }
}

function showTrace(SQLite3 $db, ?int $jobId, int $limit): void
{ $sql = 'SELECT id,atMs,level,event,jobId,runId,workerPid,processPid,message,details
    FROM (SELECT * FROM traceEvents';
  if ($jobId !== null) $sql .= ' WHERE jobId=:job';
  $sql .= ' ORDER BY id DESC LIMIT :n) ORDER BY id';
  $stmt = $db->prepare($sql);
  if ($jobId !== null) $stmt->bindValue(':job', $jobId, SQLITE3_INTEGER);
  $stmt->bindValue(':n', $limit, SQLITE3_INTEGER);
  $result = $stmt->execute();
  $count = 0;
  while ($row = $result->fetchArray(SQLITE3_ASSOC))
  { $count++;
    $details = json_decode((string) ($row['details'] ?? '{}'), true);
    if (!is_array($details)) $details = ['raw' => (string) ($row['details'] ?? '')];
    $messageEncoding = $details['_messageEncoding'] ?? null;
    unset($details['_messageEncoding']);
    if ($row['message'] !== null)
    { $details['message'] = $messageEncoding === 'base64'
        ? ['encoding' => 'base64', 'value' => (string) $row['message']]
        : $row['message'];
    }
    $fields = [];
    foreach ($details as $key => $value)
    { $label = preg_replace('/[^A-Za-z0-9_.-]/', '_', (string) $key);
      $fields[] = $label . '=' . traceValueText($value);
    }
    $level = strtoupper((string) $row['level']);
    $event = (string) $row['event'];
    if (traceIsBinary($event)) $event = 'base64:' . base64_encode($event);
    else $event = preg_replace('/\s+/u', '_', $event);
    printf('%s #%d %s job:%s run:%s worker:%s process:%s %s {%s}' . PHP_EOL
      , dateMsText($row['atMs']), (int) $row['id'], $level
      , $row['jobId'] ?? '-', $row['runId'] ?? '-'
      , $row['workerPid'] ?? '-', $row['processPid'] ?? '-'
      , $event, implode(', ', $fields));
  }
  $result->finalize();
  if (!$count) echo 'Nessuna traccia.' . PHP_EOL;
}

function showOutput(SQLite3 $db, int $jobId, string $channel, ?int $attempt): void
{ $run = $attempt === null
    ? getRow($db, 'SELECT r.*,j.command AS queuedCommand FROM runs r JOIN jobs j ON j.id=r.jobId
      WHERE r.jobId=:id ORDER BY r.attempt DESC LIMIT 1', [':id' => $jobId])
    : getRow($db, 'SELECT r.*,j.command AS queuedCommand FROM runs r JOIN jobs j ON j.id=r.jobId
      WHERE r.jobId=:id AND r.attempt=:attempt', [':id' => $jobId, ':attempt' => $attempt]);
  if ($run === null) throw new RuntimeException('Nessuna esecuzione trovata per #' . $jobId);
  echo '#', $jobId, ' tentativo ', $run['attempt'], ' exitCode ', $run['exitCode'] ?? '-', PHP_EOL;
  $resolution = getRow($db, "SELECT message FROM traceEvents WHERE runId=:run
    AND event='job.command_resolved' ORDER BY id DESC LIMIT 1", [':run' => (int) $run['id']]);
  echo 'comando: ', $resolution['message'] ?? $run['queuedCommand'], PHP_EOL;
  $telemetry = getRow($db, 'SELECT phase,lastBeatMs,lastOutputMs,observedExitCode,errorMessage
    FROM runTelemetry WHERE runId=:run', [':run' => (int) $run['id']]);
  if ($telemetry !== null)
  { echo 'fase: ', $telemetry['phase'], '  workerBeat: ', dateMsText($telemetry['lastBeatMs'])
      , '  ultimoOutput: ', dateMsText($telemetry['lastOutputMs']), PHP_EOL;
    if ($telemetry['errorMessage'] !== null) echo 'errore worker: ', $telemetry['errorMessage'], PHP_EOL;
  }
  foreach (['stdout','stderr'] as $name)
  { if ($channel !== 'both' && $channel !== $name) continue;
    echo '--- ', $name, ' ---', PHP_EOL;
    $stmt = $db->prepare('SELECT data FROM outputChunks WHERE runId=:run AND channel=:ch ORDER BY id');
    $stmt->bindValue(':run', (int) $run['id'], SQLITE3_INTEGER);
    $stmt->bindValue(':ch', $name, SQLITE3_TEXT);
    $result = $stmt->execute();
    while ($chunk = $result->fetchArray(SQLITE3_ASSOC)) fwrite(STDOUT, $chunk['data']);
    $result->finalize();
    echo PHP_EOL;
    if ($run[$name . 'Truncated'])
      echo '[ATTENZIONE: ', $name, ' troncato a 64 MiB. Totale ricevuto: ', $run[$name . 'Bytes'], ' byte]', PHP_EOL;
  }
}

// -j: struttura JSON su STDOUT, senza banner. Ogni campo metadata resta separato;
// i caratteri di controllo vengono serializzati con gli escape JSON standard.
function jsonOutputString(SQLite3 $db, int $runId, string $channel): void
{ echo '"';
  $stmt = $db->prepare('SELECT data FROM outputChunks WHERE runId=:run AND channel=:ch ORDER BY id');
  $stmt->bindValue(':run', $runId, SQLITE3_INTEGER);
  $stmt->bindValue(':ch', $channel, SQLITE3_TEXT);
  $result = $stmt->execute();
  $pending = '';
  while ($row = $result->fetchArray(SQLITE3_ASSOC))
  { $data = $pending . $row['data'];
    $pending = '';
    // Conserva un eventuale carattere UTF-8 suddiviso tra due BLOB.
    $length = strlen($data);
    if ($length > 0)
    { for ($cut = 1; $cut <= 3 && $cut <= $length; $cut++)
      { $prefix = substr($data, 0, -$cut);
        $suffix = substr($data, -$cut);
        if (preg_match('//u', $prefix) === 1
          && preg_match('/^[\xC2-\xF4][\x80-\xBF]{0,2}$/D', $suffix) === 1)
        { $pending = $suffix;
          $data = $prefix;
          break;
        }
      }
    }
    if ($data !== '')
    { $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
      echo substr($json, 1, -1);
    }
  }
  $result->finalize();
  if ($pending !== '')
  { $json = json_encode($pending, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    echo substr($json, 1, -1);
  }
  echo '"';
}

function showJsonOutput(SQLite3 $db, int $jobId, string $channel, ?int $attempt): void
{ $job = getRow($db, 'SELECT * FROM jobs WHERE id=:id', [':id' => $jobId]);
  if ($job === null) throw new RuntimeException('Job inesistente: #' . $jobId);
  $run = $attempt === null
    ? getRow($db, 'SELECT * FROM runs WHERE jobId=:job ORDER BY attempt DESC LIMIT 1'
       , [':job' => $jobId])
    : getRow($db, 'SELECT * FROM runs WHERE jobId=:job AND attempt=:try'
       , [':job' => $jobId, ':try' => $attempt]);
  if ($run === null) throw new RuntimeException('Nessuna esecuzione trovata per #' . $jobId);
  $runId = (int) $run['id'];
  $telemetry = getRow($db, 'SELECT * FROM runTelemetry WHERE runId=:run', [':run' => $runId]);
  $resolution = getRow($db, "SELECT message FROM traceEvents WHERE runId=:run
    AND event='job.command_resolved' ORDER BY id DESC LIMIT 1", [':run' => $runId]);
  $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;
  echo '{"job":', json_encode($job, $flags), ',"run":', json_encode($run, $flags);
  echo ',"telemetry":', json_encode($telemetry, $flags);
  echo ',"resolvedCommand":', json_encode($resolution['message'] ?? $job['command'], $flags);
  foreach (['stdout','stderr'] as $name)
  { echo ',"', $name, '":';
    if ($channel === 'both' || $channel === $name)
      jsonOutputString($db, $runId, $name);
    else echo 'null';
  }
  echo '}', PHP_EOL;
}

// --t: segue il runId corrente senza reinterpretare CR, LF, ANSI o altri byte.
function writeTailBytes(string $data): void
{ $length = strlen($data);
  for ($offset = 0; $offset < $length;)
  { $count = fwrite(STDOUT, substr($data, $offset));
    if ($count === false || $count === 0)
      throw new RuntimeException('Scrittura STDOUT interrotta nel tail.');
    $offset += $count;
  }
  fflush(STDOUT);
}

function tailKeyboard(): ?FFI
{ if (PHP_OS_FAMILY !== 'Windows' || !extension_loaded('FFI')) return null;
  try
  { return FFI::cdef('int _kbhit(void); int _getch(void);', 'msvcrt.dll');
  }
  catch (Throwable $error)
  { return null;
  }
}

function tailExitRequested(?FFI $keyboard): bool
{ if ($keyboard === null) return false;
  try
  { while ($keyboard->_kbhit() !== 0)
    { $key = $keyboard->_getch();
      if ($key === 27 || $key === 32 || $key === 81 || $key === 113) return true;
      if ($key === 0 || $key === 224)
      { if ($keyboard->_kbhit() !== 0) $keyboard->_getch();
      }
    }
  }
  catch (Throwable $error)
  { return false;
  }
  return false;
}

function tailNewChunks(SQLite3 $db, int $runId, string $channel, int &$lastId): void
{ $stmt = $db->prepare('SELECT id,data FROM outputChunks
    WHERE runId=:run AND channel=:ch AND id>:after ORDER BY id');
  $stmt->bindValue(':run', $runId, SQLITE3_INTEGER);
  $stmt->bindValue(':ch', $channel, SQLITE3_TEXT);
  $stmt->bindValue(':after', $lastId, SQLITE3_INTEGER);
  $result = $stmt->execute();
  while ($chunk = $result->fetchArray(SQLITE3_ASSOC))
  { writeTailBytes($chunk['data']);
    $lastId = (int) $chunk['id'];
  }
  $result->finalize();
}

function tailOutput(SQLite3 $db, string $channel): void
{ $active = getRow($db, "SELECT j.id AS jobId,j.attempt,r.id AS runId
    FROM jobs j JOIN runs r ON r.jobId=j.id AND r.attempt=j.attempt
    WHERE j.state='RUN' ORDER BY j.startedAt DESC,j.id DESC LIMIT 1");
  if ($active === null) throw new RuntimeException('Nessun job in RUN da monitorare.');
  $runId = (int) $active['runId'];
  $lastId = 0;
  $keyboard = tailKeyboard();
  if (PHP_OS_FAMILY === 'Windows' && $keyboard === null)
    fwrite(STDERR, 'Tail: tastiera ESC non disponibile; resta possibile Ctrl+C.', PHP_EOL);
  while (true)
  { // Prima svuota tutti i BLOB, inclusi quelli presenti all'aggancio.
    tailNewChunks($db, $runId, $channel, $lastId);
    $run = getRow($db, 'SELECT endedAt FROM runs WHERE id=:id', [':id' => $runId]);
    if ($run === null)
      throw new RuntimeException('Tentativo monitorato non piu presente nel database.');
    if ($run['endedAt'] !== null)
    { tailNewChunks($db, $runId, $channel, $lastId);
      return;
    }
    $runner = getRunner($db);
    if (($runner['token'] ?? null) === null || isStale($runner))
    { tailNewChunks($db, $runId, $channel, $lastId);
      throw new RuntimeException('Worker assente o heartbeat scaduto: tail interrotto senza fermare il job.');
    }
    if (tailExitRequested($keyboard)) return;
    for ($elapsed = 0; $elapsed < cqTailPollMs; $elapsed += 100)
    { usleep(100000);
      if (tailExitRequested($keyboard)) return;
    }
  }
}

function exportJsonRows(SQLite3 $db, $file, string $table, bool $blob = false): int
{ // Alcune tabelle dello schema v10 non possiedono la colonna id.
  $orderColumn = match ($table)
  { 'sqlite_sequence' => 'name'
  , 'runTelemetry' => 'runId'
  , 'fileMonitors' => 'jobId'
  , default => 'id'
  };
  $result = $db->query('SELECT * FROM "' . $table . '" ORDER BY "' . $orderColumn . '"');
  $count = 0;
  while ($row = $result->fetchArray(SQLITE3_ASSOC))
  { if ($count++ > 0) writeExport($file, ',');
    if ($blob)
    { $row['dataBase64'] = base64_encode($row['data']);
      unset($row['data']);
    }
    writeExport($file, json_encode($row
      , JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
  }
  $result->finalize();
  return $count;
}

function writeExport($file, string $data): void
{ $size = strlen($data);
  $offset = 0;
  while ($offset < $size)
  { $written = fwrite($file, substr($data, $offset));
    if ($written === false || $written === 0) throw new RuntimeException('Errore di scrittura export JSON.');
    $offset += $written;
  }
}

function exportDb(SQLite3 $db, string $filename): void
{ if ($filename === '') throw new RuntimeException('Percorso export mancante.');
  // 'x' crea un nuovo file: NON sovrascrive o tronca file esistenti.
  $file = @fopen($filename, 'xb');
  if ($file === false) throw new RuntimeException('File non creabile o gia esistente: ' . $filename);
  $counts = [];
  try
  { $db->exec('BEGIN'); // snapshot coerente, WAL consente scritture concorrenti
    try
    { writeExport($file, '{"format":"CMDqat","version":"4.4","exportedAt":');
      writeExport($file, json_encode(date('c'), JSON_THROW_ON_ERROR));
      writeExport($file, ',"database":');
      writeExport($file, json_encode(cqDbName, JSON_THROW_ON_ERROR));
      foreach (['jobs','runs','outputChunks','runner','control','runTelemetry','traceEvents','workerSessions','fileMonitors','stateHistory','sqlite_sequence'] as $table)
      { writeExport($file, ',"' . $table . '":[');
        $counts[$table] = exportJsonRows($db, $file, $table, $table === 'outputChunks');
        writeExport($file, ']');
      }
      writeExport($file, ',"schema":[');
      $result = $db->query("SELECT type,name,tbl_name,sql FROM sqlite_master WHERE sql IS NOT NULL ORDER BY type,name");
      $first = true;
      while ($row = $result->fetchArray(SQLITE3_ASSOC))
      { if (!$first) writeExport($file, ',');
        $first = false;
        writeExport($file, json_encode($row
          , JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
      }
      $result->finalize();
      writeExport($file, ']}');
      $db->exec('COMMIT');
    }
    catch (Throwable $error)
    { $db->exec('ROLLBACK');
      throw $error;
    }
    if (!fflush($file)) throw new RuntimeException('Errore flush export JSON.');
  }
  catch (Throwable $error)
  { throw new RuntimeException($error->getMessage() . ' Il file di export parziale NON e stato cancellato.', 0, $error);
  }
  finally
  { fclose($file);
  }
  echo 'Export JSON creato: ', $filename, PHP_EOL;
  echo 'Record: jobs=', $counts['jobs'], ' runs=', $counts['runs']
    , ' chunks=', $counts['outputChunks'], PHP_EOL;
}

function getId(string $text): ?int
{ if (!ctype_digit($text) || strlen($text) > 18) return null;
  $value = filter_var($text, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
  return $value === false ? null : $value;
}

function showBanner(): void
{ $source = @file_get_contents(__FILE__);
  $firstLf = $source === false ? false : strpos($source, "\n");
  $crc = $firstLf === false ? '????????' : strtoupper(hash('crc32b', substr($source, $firstLf + 1)));
  $sqliteInfo = class_exists('SQLite3') ? SQLite3::version() : ['versionString' => '-'];
  $sqlite = preg_match('/^\d+\.\d+/', $sqliteInfo['versionString'], $match)
    ? $match[0] : $sqliteInfo['versionString'];
  echo 'CMDqat ', cqRelease, ' ', $crc, '@', cqBuildYear, ' PHP ', PHP_VERSION, ' SQLite ', $sqlite,
    ' DB v', cqVersion, PHP_EOL;
  fflush(STDOUT);
}

function usage(bool $extended = false): void
{ if (!$extended)
  { echo 'Elenco breve dei comandi:', PHP_EOL;
  echo '  -a[:F1ST|WAIT|SUSP|LAST|FILE[,on|off]] <cmd>     Accoda un job', PHP_EOL;
  echo '  -l [<Status>|NEXT]                               Lista job (NEXT: F1ST/WAIT/LAST/SUSP)', PHP_EOL;
  echo '  -ll [<Status>|NEXT]                              Lista compatta', PHP_EOL;
  echo '  -lo:[-]i|[-]s|[-]t[,...]                         Ordina -ll (i:id s:stato t:time)', PHP_EOL;
  echo '  -o [id] [stdout|stderr|both] [N]                 Output del job', PHP_EOL;
  echo '  -i id [N]                                        Informazioni e storia del job', PHP_EOL;
  echo '  -cron id ["*/5 * * * *"]                        Consulta/modifica cron FILE', PHP_EOL;
  echo '  -m id|stato|FILE[,on|off] <ToStat>               Cambia stato / monitor', PHP_EOL;
  echo '  -r[:F1ST|WAIT|SUSP|LAST] id                      Riaccoda DONE/KILLED/UDEL', PHP_EOL;
  echo '  -p                                               Pausa la coda', PHP_EOL;
  echo '  -g                                               Riattiva la coda', PHP_EOL;
  echo '  --help                                           Help esteso', PHP_EOL;
  echo PHP_EOL;
  echo 'Dove:', PHP_EOL;
  echo ' <Status> = F1ST,WAIT,SUSP,LAST,FILE,RUN,KILL,DONE,UDEL,ERR', PHP_EOL;
  echo ' <ToStat> = F1ST|WAIT|SUSP|LAST|UDEL|on|off', PHP_EOL;
  echo ' <cmd>    = COMMAND [ARGUMENTS...]', PHP_EOL;
    return;
  }
  echo 'Elenco esteso dei comandi e parametri:', PHP_EOL;
  echo '  -a[:F1ST|WAIT|SUSP|LAST] COMMAND [ARGS...]', PHP_EOL;
  echo '  Accoda un job nello stato indicato (default WAIT; F1ST precede WAIT e LAST).', PHP_EOL;
  echo PHP_EOL;
  echo '  -a:FILE[,on|off] FILE [-sas WAIT|F1ST|LAST] [-cron "*/5 * * * *"] COMMAND [ARGS...]', PHP_EOL;
  echo '  FILE obbligatorio subito dopo -a:FILE; -sas e -cron prima del comando.', PHP_EOL;
  echo '  $f viene espanso subito; polling ON, -sas WAIT e cron */5 * * * * per default.', PHP_EOL;
  echo '  Lettura condivisa: primo READY e conferma al primo minuto utile dopo >=60 secondi.', PHP_EOL;
  echo PHP_EOL;
  echo '  -cron id ["*/5 * * * *"]', PHP_EOL;
  echo '  Senza espressione consulta cron; con espressione aggiorna cron e scadenza.', PHP_EOL;
  echo '  Modifica solo per FILE non READY (READY_PENDING); transazione atomica.', PHP_EOL;
  echo '  Verifica cron a cinque campi e registra variazione nel debug (-d id).', PHP_EOL;
  echo PHP_EOL;
  echo '  -d [id] [N]', PHP_EOL;
  echo '  Debug/trace degli ultimi N eventi (default 100).', PHP_EOL;
  echo PHP_EOL;
  echo '  --e FILE.json', PHP_EOL;
  echo '  Esporta il DB in JSON, inclusi BLOB Base64.', PHP_EOL;
  echo PHP_EOL;
  echo '  --f', PHP_EOL;
  echo '  AZZERA COMPLETAMENTE il DB e lo storico, solo dopo conferma; nessuna migrazione.', PHP_EOL;
  echo PHP_EOL;
  echo '  -g', PHP_EOL;
  echo '  Riattiva la coda e avvia il prossimo job F1ST, WAIT o LAST.', PHP_EOL;
  echo PHP_EOL;
  echo '  --help', PHP_EOL;
  echo '  Mostra questo help esteso.', PHP_EOL;
  echo PHP_EOL;
  echo '  -i id [N]', PHP_EOL;
  echo '  Mostra dati, monitor e storia completa del job se N omesso;', PHP_EOL;
  echo '  se N e specificato, limita la cronologia al tentativo N.', PHP_EOL;
  echo PHP_EOL;
  echo '  -j [id] [stdout|stderr|both] [N]', PHP_EOL;
  echo '  Come -o, ma output JSON su stdout.', PHP_EOL;
  echo PHP_EOL;
  echo '  -l [<Status>|NEXT]', PHP_EOL;
  echo '  Lista job; senza filtro mostra quello RUN se presente.', PHP_EOL;
  echo '  NEXT include F1ST, WAIT, LAST, SUSP (SUSP rimane sospeso).', PHP_EOL;
  echo PHP_EOL;
  echo '  -ll [<Status>|NEXT]', PHP_EOL;
  echo '  Lista compatta con gli stessi filtri di -l; senza filtro mostra tutti.', PHP_EOL;
  echo '  FILE visualizza prossima esecuzione del controllo o off.', PHP_EOL;
  echo PHP_EOL;
  echo '  -lo:[-]i|[-]s|[-]t[,...]', PHP_EOL;
  echo '  Ordinamento di -ll: 1-3 chiavi distinte (i=id, s=stato, t=tempo ultimo try).', PHP_EOL;
  echo '  Il prefisso - inverte la direzione; default ID decrescente.', PHP_EOL;
  echo PHP_EOL;
  echo '  -m id|stato|FILE[,on|off] <ToStat>', PHP_EOL;
  echo '  Modifica lo stato di job selezionati.', PHP_EOL;
  echo '  Per FILE[,on|off] sono ammessi esclusivamente UDEL, on, off.', PHP_EOL;
  echo PHP_EOL;
  echo '  -o [id] [stdout|stderr|both] [N]', PHP_EOL;
  echo '  Visualizza output del tentativo N; senza ID usa il job RUN.', PHP_EOL;
  echo PHP_EOL;
  echo '  -p', PHP_EOL;
  echo '  Mette in pausa la coda, senza interrompere il job RUN.', PHP_EOL;
  echo PHP_EOL;
  echo '  -r[:F1ST|WAIT|SUSP|LAST] id', PHP_EOL;
  echo '  Riaccoda un job DONE, KILLED o UDEL nello stato indicato.', PHP_EOL;
  echo PHP_EOL;
  echo '  --t std|err', PHP_EOL;
  echo '  Segue in tempo reale stdout o stderr del job RUN (ESC/Spazio/Q per uscire).', PHP_EOL;
  echo PHP_EOL;
  echo '  --x [id]', PHP_EOL;
  echo '  Termina il job RUN specificato (o corrente), con stato KILLED.', PHP_EOL;
  echo PHP_EOL;
  echo '  --z id|A-B|DONE|KILL|UDEL|ERR', PHP_EOL;
  echo '  Elimina job terminali DONE/KILLED/UDEL; ERR indica DONE con RC != 0.', PHP_EOL;
  echo '  Intervalli: tutti i job selezionati devono essere terminali; oltre 3 conferma.', PHP_EOL;
  echo PHP_EOL;
  echo '  --no-banner', PHP_EOL;
  echo '  Sopprime la prima riga con nome, versione e ambiente.', PHP_EOL;
  echo PHP_EOL;
  echo '  --worker', PHP_EOL;
  echo '  Worker interno attivato da Task Scheduler.', PHP_EOL;
  echo PHP_EOL;
  echo '  --monitor', PHP_EOL;
  echo '  Controlla i monitor FILE in scadenza; pianificato ogni minuto.', PHP_EOL;
}

// Se -o non indica un ID, accetta facoltativamente il canale e il tentativo:
// -o / -o stderr / -o both 2, oltre alla sintassi storica -o ID stderr 2.
function outputArgs(array $args): ?array
{ $id = null;
  if ($args && getId($args[0]) !== null) $id = getId(array_shift($args));
  if (count($args) > 2) return null;
  $channel = strtolower($args[0] ?? 'both');
  if (!in_array($channel, ['stdout','stderr','both'], true)) return null;
  $attempt = count($args) > 1 ? getId($args[1]) : null;
  if (count($args) > 1 && $attempt === null) return null;
  return [$id, $channel, $attempt];
}

// Cron UNIX a cinque campi; DOM/DOW adottano la semantica OR di cron.
function cronField(string $field, int $min, int $max, bool $dow = false): array
{ $values=[];
  foreach (explode(',', $field) as $part)
  { if (!preg_match('/^(\*|\d+(?:-\d+)?)(?:\/(\d+))?$/D', $part, $m))
      throw new RuntimeException('Espressione cron non valida: ' . $field);
    $step=isset($m[2])?(int)$m[2]:1;
    if ($step<1) throw new RuntimeException('Passo cron nullo.');
    if ($m[1]==='*') { $a=$min; $b=$max; }
    elseif (str_contains($m[1],'-')) { [$a,$b]=array_map('intval',explode('-',$m[1])); }
    else { $a=(int)$m[1]; $b=isset($m[2])?$max:$a; }
    if ($a<$min || $b>$max || $a>$b) throw new RuntimeException('Intervallo cron non valido.');
    for ($i=$a;$i<=$b;$i+=$step) $values[$dow && $i===7?0:$i]=true;
  }
  return $values;
}
function cronValidate(string $cron): array
{ $fields=preg_split('/\s+/',trim($cron));
  if (count($fields)!==5) throw new RuntimeException('Cron richiede cinque campi.');
  return [cronField($fields[0],0,59),cronField($fields[1],0,23)
    ,cronField($fields[2],1,31),cronField($fields[3],1,12)
    ,cronField($fields[4],0,7,true),$fields[2]==='*',$fields[4]==='*'];
}
function cronMatches(array $spec, int $stamp): bool
{ [$mi,$h,$dom,$mon,$dow,$domAny,$dowAny]=$spec;
  $date=getdate($stamp);
  if (!isset($mi[$date['minutes']],$h[$date['hours']],$mon[$date['mon']])) return false;
  $day=isset($dom[$date['mday']]); $week=isset($dow[$date['wday']]);
  return $domAny || $dowAny ? ($day && $week) : ($day || $week);
}
function cronNext(string $cron, int $after): int
{ $spec=cronValidate($cron);
  $stamp=intdiv($after,60)*60+60;
  for ($i=0;$i<1051200;$i++,$stamp+=60)
    if (cronMatches($spec,$stamp)) return $stamp;
  throw new RuntimeException('Nessuna scadenza cron entro due anni.');
}

// -cron ID legge; -cron ID ESPRESSIONE cambia soltanto FILE non READY_PENDING.
// La verifica dello stato, la scadenza e il log sono atomici con il monitor.
function commandCron(SQLite3 $db, int $id, ?string $expression): void
{ if ($expression === null)
  { $row=getRow($db,'SELECT j.state,m.cron,m.lastResult FROM jobs j
      LEFT JOIN fileMonitors m ON m.jobId=j.id WHERE j.id=:id',[':id'=>$id]);
    if ($row===null) throw new RuntimeException('Job inesistente: #'.$id);
    if ($row['state']!=='FILE' || $row['cron']===null)
      throw new RuntimeException('Il cron e disponibile solo per job in stato FILE: #'.$id);
    echo 'Job #',$id,' | Cron: ',$row['cron'],PHP_EOL;
    if ($row['lastResult']==='READY_PENDING') echo 'READY: modifica cron vietata.',PHP_EOL;
    return;
  }
  cronValidate($expression); // rifiuta l'espressione prima di aprire una transazione
  $modified=inTransaction($db,function()use($db,$id,$expression):array
  { $row=getRow($db,'SELECT j.state,m.cron,m.lastResult FROM jobs j
      LEFT JOIN fileMonitors m ON m.jobId=j.id WHERE j.id=:id',[':id'=>$id]);
    if ($row===null) throw new RuntimeException('Job inesistente: #'.$id);
    if ($row['state']!=='FILE' || $row['cron']===null)
      throw new RuntimeException('Modifica cron consentita solo in stato FILE: #'.$id);
    if ($row['lastResult']==='READY_PENDING')
      throw new RuntimeException('Job #'.$id.' in READY: modifica cron vietata fino alla conferma.');
    $next=cronNext($expression,time());
    $old=$row['cron'];
    putSql($db,'UPDATE fileMonitors SET cron=:cron,nextCheckAt=:next WHERE jobId=:id',
      [':cron'=>$expression,':next'=>$next,':id'=>$id]);
    traceEvent($db,'INFO','file.cron_changed',['id'=>$id],
      ['oldCron'=>$old,'newCron'=>$expression,'nextCheckAt'=>$next]);
    return ['old'=>$old,'next'=>$next];
  });
  echo 'Job #',$id,' | Cron: ',$modified['old'],' -> ',$expression,
    ' | Prossima scadenza: ',dateText($modified['next']),PHP_EOL;
}

// Risolve il file monitorato rispetto alla PWD salvata all'accodamento,
// non rispetto alla PWD del monitor Task Scheduler. Nessuna modifica al DB.
function monitorFilePath(string $filePath, string $workDir): string
{ if (preg_match('~^(?:[A-Za-z]:[\\\\/]|[\\\\/]{2})~', $filePath) === 1)
    return $filePath; // percorso assoluto con drive oppure UNC
  if (preg_match('~^[A-Za-z]:~', $filePath) === 1)
    throw new RuntimeException('Percorso FILE relativo all unita non supportato: usare un path assoluto.');
  if ($workDir === '') throw new RuntimeException('CWD del job mancante.');
  if (preg_match('~^[\\\\/]~', $filePath) === 1)
  { // \cartella: radice della stessa unita della CWD (non UNC).
    if (preg_match('~^([A-Za-z]:)[\\\\/]~', $workDir, $match) !== 1)
      throw new RuntimeException('Percorso FILE dalla radice senza drive della CWD.');
    return $match[1] . $filePath;
  }
  return rtrim($workDir, '\\/') . '\\' . $filePath;
}

// Valida disponibilita via CreateFileW: GENERIC_READ + FILE_SHARE_READ (lettura condivisa).
// Nessuna conversione del file in contenuti o modifica al file.
function fileAvailability(string $path): string
{ if (!is_file($path)) return 'ABSENT';
  if (PHP_OS_FAMILY!=='Windows')
  { $f=@fopen($path,'rb');
    if ($f===false) return 'ERROR:OPEN';
    $ok=flock($f,LOCK_EX|LOCK_NB); if ($ok) flock($f,LOCK_UN);
    fclose($f);
    return $ok?'READY':'BUSY';
  }
  if (!extension_loaded('FFI')) return 'ERROR:FFI_UNAVAILABLE';
  $utf16=iconv('UTF-8','UTF-16LE',$path);
  if ($utf16===false) return 'ERROR:PATH_ENCODING';
  $raw=$utf16."\0\0";
  $ffi=FFI::cdef('void *CreateFileW(const unsigned short *, unsigned long, unsigned long,
    void *, unsigned long, unsigned long, void *);
    int CloseHandle(void *); unsigned long GetLastError(void);','kernel32.dll');
  $buf=$ffi->new('unsigned short['.intdiv(strlen($raw),2).']');
  FFI::memcpy($buf,$raw,strlen($raw));
  $handle=$ffi->CreateFileW($buf,0x80000000,0x00000001,null,3,0x80,null);
  if ($handle == $ffi->cast('void *', -1))
  { $code=$ffi->GetLastError();
    if ($code===32 || $code===33) return 'BUSY';
    if ($code===2 || $code===3) return 'ABSENT';
    return 'ERROR:WIN32_'.$code;
  }
  $ffi->CloseHandle($handle);
  return 'READY';
}

// Ogni monitor ha un cron autonomo. La prima risposta READY avvia una conferma
// persistente (READY_PENDING) dopo >=60 secondi, anche quando il cron e' piu lento.
// Si riusano lastResult, lastCheckMs e nextCheckAt dello schema v10; niente migrazioni.
function monitorFiles(SQLite3 $db): void
{ $now=time();
  $result=$db->query('SELECT m.jobId,m.filePath,j.workDir,m.cron,m.nextCheckAt,m.lastResult,m.lastCheckMs
    FROM fileMonitors m JOIN jobs j ON j.id=m.jobId
    WHERE m.pollOn=1 AND j.state=\'FILE\' AND m.nextCheckAt<='. $now
    . ' ORDER BY m.nextCheckAt,m.jobId');
  $due=[];
  while ($row=$result->fetchArray(SQLITE3_ASSOC)) $due[]=$row;
  $result->finalize();
  foreach ($due as $m)
  { // Un monitor modificato nel frattempo non deve produrre una transizione indebita.
    try
    { $status=fileAvailability(monitorFilePath($m['filePath'], $m['workDir']));
    }
    catch (Throwable $error)
    { $status='ERROR:PATH';
      traceEvent($db, 'WARN', 'file.path_invalid', ['id' => (int)$m['jobId']]
        , ['reason' => $error->getMessage()]);
    }
    $checkAt=nowMs();
    $transition=inTransaction($db,function()use($db,$m,$status,$checkAt):?string
    { $id=(int)$m['jobId'];
      $current=getRow($db,'SELECT j.state,m.pollOn,m.cron,m.nextCheckAt,m.startAs,
        m.lastResult,m.lastCheckMs FROM jobs j JOIN fileMonitors m ON m.jobId=j.id
        WHERE j.id=:id',[':id'=>$id]);
      if ($current===null || $current['state']!=='FILE' || (int)$current['pollOn']!==1
        || $current['cron']!==$m['cron']
        || (int)$current['nextCheckAt']!==(int)$m['nextCheckAt']
        || $current['lastResult']!==$m['lastResult']
        || $current['lastCheckMs']!==$m['lastCheckMs']) return null;
      $pending=$current['lastResult']==='READY_PENDING';
      $nowSeconds=intdiv($checkAt,1000);
      if ($pending && $current['lastCheckMs']!==null
        && $checkAt-(int)$current['lastCheckMs']<60000)
      { // Protezione se lo scheduler viene richiamato prima dei 60 secondi.
        $next=intdiv((int)$current['lastCheckMs']+60000+59999,60000)*60;
        putSql($db,'UPDATE fileMonitors SET nextCheckAt=:next WHERE jobId=:id',
          [':next'=>$next,':id'=>$id]);
        return '';
      }
      $next=cronNext($current['cron'],$nowSeconds);
      if ($status==='READY' && !$pending)
      { // Conferma schedulata al primo minuto utile, non al successivo cron.
        $next=intdiv($checkAt+60000+59999,60000)*60;
        putSql($db,"UPDATE fileMonitors SET lastCheckMs=:at,nextCheckAt=:next,
          lastResult='READY_PENDING' WHERE jobId=:id",
          [':at'=>$checkAt,':next'=>$next,':id'=>$id]);
        return 'PENDING';
      }
      putSql($db,'UPDATE fileMonitors SET lastCheckMs=:at,nextCheckAt=:next,lastResult=:result WHERE jobId=:id',
        [':at'=>$checkAt,':next'=>$next,':result'=>$status,':id'=>$id]);
      if ($status==='READY' && $pending)
      { $dest=$current['startAs'];
        putSql($db,'UPDATE jobs SET state=:dest,queuedAt=:at WHERE id=:id AND state=\'FILE\'',
          [':dest'=>$dest,':at'=>$nowSeconds,':id'=>$id]);
        return $dest;
      }
      return '';
    });
    if ($transition===null) continue;
    echo '#',$m['jobId'],' ',$status,($transition==='PENDING'?' (conferma tra >=60 s)'
      :($transition!==''?' -> '.$transition:'')),PHP_EOL;
    if ($transition!=='' && $transition!=='PENDING') wakeQueue($db);
  }
}
function showInfo(SQLite3 $db, int $id, ?int $attempt): void
{ $job=getRow($db,'SELECT * FROM jobs WHERE id=:id',[':id'=>$id]);
  if ($job===null) throw new RuntimeException('Job inesistente: #'.$id);
  $n=$attempt??(int)$job['attempt'];
  if ($n>(int)$job['attempt']) throw new RuntimeException('Tentativo inesistente: '.$n);
  $run=$n>0?getRow($db,'SELECT * FROM runs WHERE jobId=:id AND attempt=:n',[':id'=>$id,':n'=>$n]):null;
  if ($n>0 && $run===null) throw new RuntimeException('Tentativo non presente: '.$n);
  echo 'Job #',$id,' | TRY:',$n,' | Creato: ',dateText($job['createdAt']),PHP_EOL;
  echo 'CWD: ',$job['workDir'],PHP_EOL;
  echo 'Comando: ',$job['command'],PHP_EOL;
  echo 'Argomenti: ',$job['arguments'],PHP_EOL;
  $q=$db->prepare($attempt===null
    ? 'SELECT atMs,fromState,toState FROM stateHistory WHERE jobId=:id ORDER BY id'
    : 'SELECT atMs,fromState,toState FROM stateHistory WHERE jobId=:id AND attempt=:n ORDER BY id');
  $q->bindValue(':id',$id,SQLITE3_INTEGER);
  if ($attempt!==null) $q->bindValue(':n',$n,SQLITE3_INTEGER);
  $r=$q->execute(); $last=null;
  echo 'Cronologia stati:',PHP_EOL;
  while ($h=$r->fetchArray(SQLITE3_ASSOC))
  { echo '  ',dateMsText($h['atMs']),'  ',($h['fromState']??'(creazione)'),' -> ',$h['toState'],PHP_EOL;
    $last=$h['toState'];
  }
  $r->finalize();
  echo 'Stato finale/attuale: ',($n===(int)$job['attempt']?$job['state']:($last??'NON DISPONIBILE')),PHP_EOL;
  if ($n===(int)$job['attempt'])
  { $mon=getRow($db,'SELECT * FROM fileMonitors WHERE jobId=:id',[':id'=>$id]);
    if ($mon!==null)
    { echo 'FILE: ',$mon['filePath'],' | polling: ',((int)$mon['pollOn']?'ON':'OFF'),PHP_EOL;
      echo 'Cron: ',$mon['cron'],' | start as: ',$mon['startAs'],PHP_EOL;
      echo 'Modifica cron: ',($job['state']!=='FILE'?'VIETATA (stato '.$job['state'].')'
        : ($mon['lastResult']==='READY_PENDING'?'VIETATA (READY)':'consentita')),PHP_EOL;
      echo 'Ultimo controllo: ',dateMsText($mon['lastCheckMs']), ' | Esito: ',
        ($mon['lastResult']==='READY_PENDING'?'READY (conferma pendente)':($mon['lastResult']??'-')),PHP_EOL;
      if ($mon['lastResult']==='READY_PENDING')
      { echo 'Prima disponibilita READY: ',dateMsText($mon['lastCheckMs']),PHP_EOL;
        echo 'Conferma consentita dalle: ',dateMsText((int)$mon['lastCheckMs']+60000),PHP_EOL;
      }
      echo ($mon['lastResult']==='READY_PENDING'?'Prossima verifica prevista: ':'Prossima scadenza: '),
        ($job['state']!=='FILE'?'(monitor non attivo)':dateText($mon['nextCheckAt'])),PHP_EOL;
    }
  }
  $t=$run!==null?getRow($db,'SELECT lastBeatMs,lastOutputMs FROM runTelemetry WHERE runId=:id',[':id'=>$run['id']]):null;
  echo 'workerBeat: ',dateMsText($t['lastBeatMs']??null),PHP_EOL;
  echo 'ultimoOutput: ',dateMsText($t['lastOutputMs']??null),PHP_EOL;
}

function main(array $argv): int
{ if (PHP_SAPI !== 'cli')
  { fwrite(STDERR, 'Solo esecuzione CLI.' . PHP_EOL);
    return 1;
  }
  // Opzione globale: consentita prima o dopo qualunque comando e piu volte.
  $noBanner = false;
  $effective = [$argv[0]];
  foreach (array_slice($argv, 1) as $argument)
  { if ($argument === '--no-banner') $noBanner = true;
    else $effective[] = $argument;
  }
  $argv = $effective;
  $command = $argv[1] ?? '';
  $GLOBALS['cqWorkerInvocation'] = $command === '--worker';
  $jsonMode = $command === '-j';
  $tailMode = $command === '--t';
  if (!$noBanner && !$jsonMode && !$tailMode) showBanner();
  if (!class_exists('SQLite3'))
  { fwrite(STDERR, 'Estensione PHP SQLite3 non disponibile.' . PHP_EOL);
    return 1;
  }
  if ($command === '' || $command === '-h' || $command === '--help')
  { usage($command === '-h' || $command === '--help');
    return 0;
  }
  $addState = null;
  $rerunState = null;
  if (preg_match('/^-a(?::(F1ST|WAIT|SUSP|LAST|FILE)(?:,(ON|OFF))?)?$/iD', $command, $match) === 1)
  { $addState = strtoupper($match[1] ?? 'WAIT');
    $addPolling = strtoupper($match[2] ?? 'ON');
    if (isset($match[2]) && $addState !== 'FILE') $addState = null;
    $command = '-a';
  }
  if (preg_match('/^-r(?::(F1ST|WAIT|SUSP|LAST))?$/iD', $command, $match) === 1)
  { $rerunState = strtoupper($match[1] ?? 'WAIT');
    $command = '-r';
  }
  $id = in_array($command, ['-r','--x'], true) ? getId($argv[2] ?? '') : null;
  $output = in_array($command, ['-o','-j'], true) ? outputArgs(array_slice($argv, 2)) : null;
  $listFilters = $command === '-l' && count($argv) >= 3
    ? parseListFilters(implode(' ', array_slice($argv, 2))) : null;
  $compactFilters = null;
  $compactOrder = [['i', true]];
  $compactValid = true;
  if ($command === '-ll')
  { $filterParts = [];
    $orderSeen = false;
    foreach (array_slice($argv, 2) as $argument)
    { if (strncasecmp($argument, '-lo:', 4) === 0)
      { if ($orderSeen) $compactValid = false;
        else
        { $orderSeen = true;
          $parsed = parseCompactOrder(substr($argument, 4));
          if ($parsed === null) $compactValid = false;
          else $compactOrder = $parsed;
        }
      }
      else $filterParts[] = $argument;
    }
    if ($filterParts)
    { $compactFilters = parseListFilters(implode(' ', $filterParts));
      if ($compactFilters === null) $compactValid = false;
    }
  }
  $moveSource = $command === '-m' ? trim($argv[2] ?? '') : null;
  $moveId = $moveSource !== null ? getId($moveSource) : null;
  $moveFilter = $moveSource !== null && $moveId === null ? strtoupper($moveSource) : null;
  $moveState = $command === '-m' ? strtoupper(trim($argv[3] ?? '')) : null;
  $addMonitor = null;
  $addArgs = array_slice($argv,2);
  if ($command === '-a' && $addState === 'FILE')
  { $path=array_shift($addArgs);
    $sas='WAIT'; $cron='*/5 * * * *'; $sasSeen=false; $cronSeen=false;
    while (isset($addArgs[0]) && in_array(strtolower($addArgs[0]),['-sas','-cron'],true))
    { $flag=strtolower(array_shift($addArgs)); $value=array_shift($addArgs);
      if ($value===null) { $addState=null; break; }
      if ($flag==='-sas')
      { if ($sasSeen || !in_array(strtoupper($value),['WAIT','F1ST','LAST'],true)) { $addState=null; break; }
        $sas=strtoupper($value); $sasSeen=true;
      }
      else { if ($cronSeen) { $addState=null; break; } $cron=$value; $cronSeen=true; }
    }
    if ($addState!==null)
    { if (is_string($path) && in_array(strtolower($path), ['-cron','-sas'],true))
        $addState = null;
      try { cronValidate($cron); } catch (Throwable $e) { $addState=null; }
      if ($path===null || $path==='' || !$addArgs) $addState=null;
      else $addMonitor=['path'=>$path,'on'=>$addPolling==='ON'?1:0,'sas'=>$sas,'cron'=>$cron];
    }
  }
  elseif ($command === '-a' && (isset($addArgs[0]) && in_array(strtolower($addArgs[0]),['-sas','-cron'],true)
    || isset($addArgs[1]) && in_array(strtolower($addArgs[1]),['-sas','-cron'],true))) $addState=null;
  if (!in_array($command, ['-a','-l','-ll','-cron','-r','-m','--z','--f','-o','-j','-d','--t','--e','-p','-g','--x','-i'
    , '--worker','--monitor'], true)
    || $command === '-a' && (count($argv) < 3 || $addState === null)
    || $command === '-l' && count($argv) >= 3 && $listFilters === null
    || $command === '-ll' && !$compactValid
    || $command === '-r' && ($rerunState === null || $id === null || count($argv) !== 3)
    || $command === '-m' && (count($argv) !== 4
       || !in_array($moveState, ['F1ST','WAIT','SUSP','LAST','UDEL','ON','OFF'], true)
       || ($moveId === null && !in_array($moveFilter, ['F1ST','WAIT','SUSP','LAST','FILE','FILE,ON','FILE,OFF'], true)))
    || $command === '-cron' && (count($argv)<3 || count($argv)>4 || getId($argv[2])===null)
    || $command === '-i' && (count($argv)<3 || count($argv)>4 || getId($argv[2])===null
      || count($argv)===4 && getId($argv[3])===null)
    || $command === '--monitor' && count($argv)!==2
    || $command === '--x' && (count($argv) > 3 || count($argv) === 3 && $id === null)
    || $command === '--z' && count($argv) !== 3
    || $command === '--f' && count($argv) !== 2
    || $command === '--e' && (count($argv) !== 3 || $argv[2] === '')
    || in_array($command, ['-o','-j'], true) && $output === null
    || $command === '-d' && (count($argv) > 4
      || count($argv) >= 3 && getId($argv[2]) === null
      || count($argv) === 4 && (getId($argv[3]) === null || getId($argv[3]) > 10000))
    || $command === '--t' && (count($argv) !== 3
      || !in_array(strtolower($argv[2]), ['std','err'], true))
    || in_array($command, ['-p','-g'], true) && count($argv) !== 2
    || $command === '--worker' && count($argv) !== 2)
  { usage();
    return 1;
  }
  try
  { $db = getDb(in_array($command, ['-l','-ll','-o','-j','-d','--t','--e','-i'], true)
      || ($command === '-cron' && count($argv)===3)
      , $command === '--f');
    if ($command === '-a') addJob($db, $addArgs, $addState, $addMonitor);
    elseif ($command === '-cron') commandCron($db, getId($argv[2]), $argv[3] ?? null);
    elseif ($command === '-i') showInfo($db, getId($argv[2]), isset($argv[3]) ? getId($argv[3]) : null);
    elseif ($command === '--monitor') monitorFiles($db);
    elseif ($command === '-l') listJobs($db, $listFilters);
    elseif ($command === '-ll') listCompactJobs($db, $compactFilters, $compactOrder);
    elseif ($command === '-r') rerunJob($db, $id, $rerunState);
    elseif ($command === '-m') moveJobs($db, $moveId ?? $moveFilter, $moveState);
    elseif ($command === '-p') pauseQueue($db);
    elseif ($command === '-g') resumeQueue($db);
    elseif ($command === '--x') killJob($db, $id);
    elseif ($command === '--z') clearJobs($db, $argv[2]);
    elseif ($command === '--f') flushDb($db);
    elseif (in_array($command, ['-o','-j'], true))
    { [$outputId, $channel, $attempt] = $output;
      if ($outputId === null)
      { $running = getRow($db, "SELECT id FROM jobs WHERE state='RUN' ORDER BY startedAt DESC,id DESC LIMIT 1");
        if ($running === null)
          throw new RuntimeException('Nessun job RUN corrente per ' . $command . '.');
        $outputId = (int) $running['id'];
      }
      if ($command === '-j') showJsonOutput($db, $outputId, $channel, $attempt);
      else showOutput($db, $outputId, $channel, $attempt);
    }
    elseif ($command === '--e') exportDb($db, $argv[2]);
    elseif ($command === '-d') showTrace($db, isset($argv[2]) ? getId($argv[2]) : null
      , isset($argv[3]) ? getId($argv[3]) : 100);
    elseif ($command === '--t') tailOutput($db, strtolower($argv[2]) === 'std' ? 'stdout' : 'stderr');
    elseif ($command === '--worker') runWorker($db);
    $db->close();
  }
  catch (Throwable $error)
  { fwrite(STDERR, 'CMDqat: ' . $error->getMessage() . PHP_EOL);
    return 1;
  }
  return 0;
}

exit(main($argv));
?>