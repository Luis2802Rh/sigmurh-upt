<?php
/**
 * ============================================================================
 * SIGMURH — ADAPTADORES MONGODB COMPATIBLES CON PHP ANTIGUO (PHP 7.2 / 7.4 / 8.x)
 * Archivo: api/core/mongo_legacy_driver.php
 * ============================================================================
 * Permite conectar, registrar, actualizar, agregar y consultar documentos en
 * MongoDB Atlas CONSERVANDO cualquier versión antigua de PHP (ej. PHP 7.4) sin
 * depender de `vendor/autoload.php` (que exigía PHP >= 8.1):
 *
 *   1. `SigmurhMongoExtDriverCollection`: usa `MongoDB\Driver\Manager` directo
 *      cuando la extensión C `ext-mongodb` está cargada en PHP 7.4 / 8.0.
 *   2. `SigmurhPurePhpMongoWireClient` + `SigmurhPurePhpMongoCollection`:
 *      implementa el protocolo binario oficial de MongoDB (`OP_MSG` + BSON +
 *      `SCRAM-SHA-1`/`SCRAM-SHA-256` sobre TLS 27017) en 100 % PHP puro usando
 *      únicamente `openssl` (sin requerir `ext-mongodb` ni Composer).
 * ============================================================================
 */

if (!class_exists('SigmurhMongoExtDriverCollection')) {
    /**
     * Adaptador sobre `MongoDB\Driver\Manager` (compatible con PHP 7.4 + ext-mongodb sin Composer)
     */
    class SigmurhMongoExtDriverCollection
    {
        /** @var \MongoDB\Driver\Manager */
        private $manager;
        /** @var string */
        private $database;
        /** @var string */
        private $collection;

        public function __construct($manager, string $database, string $collection)
        {
            $this->manager = $manager;
            $this->database = $database;
            $this->collection = $collection;
        }

        public function createIndex(array $keys, array $options = []): string
        {
            $name = (string)($options['name'] ?? ('idx_' . implode('_', array_keys($keys))));
            $cmd = new \MongoDB\Driver\Command([
                'createIndexes' => $this->collection,
                'indexes'       => [
                    array_merge(['key' => $keys, 'name' => $name], $options),
                ],
            ]);
            $this->manager->executeCommand($this->database, $cmd);
            return $name;
        }

        public function find(array $filter = [], array $options = []): array
        {
            $qOpts = [];
            if (!empty($options['sort'])) {
                $qOpts['sort'] = $options['sort'];
            }
            if (!empty($options['limit'])) {
                $qOpts['limit'] = (int)$options['limit'];
            }
            if (!empty($options['projection'])) {
                $qOpts['projection'] = $options['projection'];
            }
            $query = new \MongoDB\Driver\Query((object)$filter, $qOpts);
            $cursor = $this->manager->executeQuery($this->database . '.' . $this->collection, $query);
            return iterator_to_array($cursor);
        }

        public function findOne(array $filter = [], array $options = [])
        {
            $options['limit'] = 1;
            $rows = $this->find($filter, $options);
            return $rows[0] ?? null;
        }

        public function updateOne(array $filter, array $update, array $options = [])
        {
            $bulk = new \MongoDB\Driver\BulkWrite();
            $bulk->update((object)$filter, $update, [
                'multi'  => false,
                'upsert' => !empty($options['upsert']),
            ]);
            $res = $this->manager->executeBulkWrite($this->database . '.' . $this->collection, $bulk);
            return new SigmurhMongoWriteResult(
                (int)$res->getUpsertedCount(),
                (int)$res->getMatchedCount()
            );
        }

        public function updateMany(array $filter, array $update, array $options = [])
        {
            $bulk = new \MongoDB\Driver\BulkWrite();
            $bulk->update((object)$filter, $update, [
                'multi'  => true,
                'upsert' => !empty($options['upsert']),
            ]);
            $res = $this->manager->executeBulkWrite($this->database . '.' . $this->collection, $bulk);
            return new SigmurhMongoWriteResult(
                (int)$res->getUpsertedCount(),
                (int)$res->getMatchedCount()
            );
        }

        public function deleteOne(array $filter): int
        {
            $bulk = new \MongoDB\Driver\BulkWrite();
            $bulk->delete((object)$filter, ['limit' => 1]);
            $res = $this->manager->executeBulkWrite($this->database . '.' . $this->collection, $bulk);
            return (int)$res->getDeletedCount();
        }

        public function countDocuments(array $filter = []): int
        {
            $cmd = new \MongoDB\Driver\Command([
                'count' => $this->collection,
                'query' => (object)$filter,
            ]);
            $cursor = $this->manager->executeCommand($this->database, $cmd);
            $arr = $cursor->toArray();
            if (!empty($arr[0]) && isset($arr[0]->n)) {
                return (int)$arr[0]->n;
            }
            return 0;
        }

        public function aggregate(array $pipeline): array
        {
            $normPipe = [];
            foreach ($pipeline as $stage) {
                if (isset($stage['$match']) && is_array($stage['$match']) && empty($stage['$match'])) {
                    $stage['$match'] = (object)[];
                }
                $normPipe[] = $stage;
            }
            $cmd = new \MongoDB\Driver\Command([
                'aggregate' => $this->collection,
                'pipeline'  => $normPipe,
                'cursor'    => (object)[],
            ]);
            $cursor = $this->manager->executeCommand($this->database, $cmd);
            return iterator_to_array($cursor);
        }
    }
}

if (!class_exists('SigmurhMongoWriteResult')) {
    class SigmurhMongoWriteResult
    {
        /** @var int */
        private $upserted;
        /** @var int */
        private $matched;

        public function __construct(int $upserted, int $matched)
        {
            $this->upserted = $upserted;
            $this->matched = $matched;
        }

        public function getUpsertedCount(): int
        {
            return $this->upserted;
        }

        public function getMatchedCount(): int
        {
            return $this->matched;
        }
    }
}

if (!class_exists('SigmurhPurePhpMongoWireClient')) {
    /**
     * Cliente nativo en PHP puro (compatible con PHP 7.1 / 7.2 / 7.3 / 7.4 / 8.x sin ext-mongodb ni Composer)
     * Habla directamente MongoDB Wire Protocol (OP_MSG 2013 + BSON + SCRAM sobre TLS 27017).
     */
    class SigmurhPurePhpMongoWireClient
    {
        private $socket = null;
        /** @var int */
        private $reqId = 1;
        /** @var string */
        private $database;
        /** @var string */
        private $username;
        /** @var string */
        private $password;
        /** @var array */
        private $hosts;
        /** @var int */
        private $timeoutSec;

        public function __construct(array $hosts, string $database, string $username, string $password, int $timeoutMs = 5000)
        {
            $this->hosts = $hosts;
            $this->database = $database;
            $this->username = $username;
            $this->password = $password;
            $this->timeoutSec = max(4, (int)ceil($timeoutMs / 1000));
        }

        public function __destruct()
        {
            $this->close();
        }

        public function close(): void
        {
            if (is_resource($this->socket)) {
                @fclose($this->socket);
            }
            $this->socket = null;
        }

        public function getDatabaseName(): string
        {
            return $this->database;
        }

        public static function resolveAtlasHosts(string $uri): array
        {
            $hosts = [];
            if (preg_match('#^mongodb\+srv://([^/?]+)#i', $uri, $m)) {
                $srvDomain = $m[1];
                if (strpos($srvDomain, '@') !== false) {
                    $parts = explode('@', $srvDomain);
                    $srvDomain = end($parts);
                }
                if (function_exists('dns_get_record') && defined('DNS_SRV')) {
                    $records = @dns_get_record('_mongodb._tcp.' . $srvDomain, DNS_SRV);
                    if (is_array($records)) {
                        foreach ($records as $r) {
                            if (!empty($r['target'])) {
                                $hosts[] = $r['target'] . ':' . (int)($r['port'] ?? 27017);
                            }
                        }
                    }
                }
            } elseif (preg_match('#^mongodb://([^/?]+)#i', $uri, $m)) {
                $rawHosts = $m[1];
                if (strpos($rawHosts, '@') !== false) {
                    $parts = explode('@', $rawHosts);
                    $rawHosts = end($parts);
                }
                foreach (explode(',', $rawHosts) as $h) {
                    $h = trim($h);
                    if ($h !== '') {
                        $hosts[] = (strpos($h, ':') !== false) ? $h : ($h . ':27017');
                    }
                }
            }

            // Los nodos se resuelven dinámicamente vía DNS SRV o lista directa mongodb://host1:27017,host2:27017/
            return array_values(array_unique($hosts));
        }

        public function connectAndAuthenticate(): float
        {
            $t0 = microtime(true);
            $lastErr = 'No se encontraron nodos MongoDB para conectar.';

            foreach ($this->hosts as $hp) {
                try {
                    $sock = $this->openTlsSocket($hp);
                    $this->socket = $sock;
                    $hello = $this->command('admin', ['ismaster' => 1]);
                    if (!empty($hello['isWritablePrimary']) || !empty($hello['ismaster'])) {
                        break;
                    }
                    if (!empty($hello['primary']) && is_string($hello['primary'])) {
                        $this->close();
                        $this->socket = $this->openTlsSocket($hello['primary']);
                        $this->command('admin', ['ismaster' => 1]);
                        break;
                    }
                    $this->close();
                } catch (\Throwable $e) {
                    $lastErr = $e->getMessage();
                    $this->close();
                }
            }

            if (!is_resource($this->socket)) {
                throw new \RuntimeException("Salida TCP 27017 bloqueada o inalcanzable hacia MongoDB Atlas ({$lastErr})");
            }

            // Atlas utiliza por defecto SCRAM-SHA-1 (con digest MD5 de usuario:mongo:clave) o SCRAM-SHA-256
            try {
                $this->authenticateScram('SCRAM-SHA-1');
            } catch (\Throwable $e1) {
                $this->authenticateScram('SCRAM-SHA-256');
            }

            return round((microtime(true) - $t0) * 1000, 2);
        }

        public function selectCollection(string $collectionName): SigmurhPurePhpMongoCollection
        {
            return new SigmurhPurePhpMongoCollection($this, $this->database, $collectionName);
        }

        private function openTlsSocket(string $hostPort)
        {
            // Paso 1: Abrir primero TCP puro para distinguir bloqueo de puerto en hosting vs rechazo de IP en Atlas durante TLS
            $errnoTcp = 0;
            $errstrTcp = '';
            $tcpSock = @stream_socket_client(
                'tcp://' . $hostPort,
                $errnoTcp,
                $errstrTcp,
                $this->timeoutSec,
                STREAM_CLIENT_CONNECT
            );
            if (!is_resource($tcpSock)) {
                throw new \RuntimeException("Firewall del hosting bloqueó salida TCP {$hostPort} (código {$errnoTcp}: {$errstrTcp})");
            }
            stream_set_timeout($tcpSock, $this->timeoutSec);

            // Paso 2: Activar TLS sobre el socket TCP ya conectado
            $crypto = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
            if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) {
                $crypto |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
            }
            stream_context_set_option($tcpSock, 'ssl', 'SNI_enabled', true);
            $parts = explode(':', $hostPort, 2);
            stream_context_set_option($tcpSock, 'ssl', 'peer_name', $parts[0]);
            stream_context_set_option($tcpSock, 'ssl', 'verify_peer', false);
            stream_context_set_option($tcpSock, 'ssl', 'verify_peer_name', false);

            $tlsEnabled = @stream_socket_enable_crypto($tcpSock, true, $crypto);
            if ($tlsEnabled !== true) {
                @fclose($tcpSock);
                throw new \RuntimeException("Puerto TCP 27017 abierto, pero MongoDB Atlas cortó el handshake TLS en {$hostPort} (la IP saliente del hosting NO está autorizada en MongoDB Atlas -> Network Access)");
            }
            return $tcpSock;
        }

        private function authenticateScram(string $mechanism): void
        {
            $isSha1 = ($mechanism === 'SCRAM-SHA-1');
            $algo = $isSha1 ? 'sha1' : 'sha256';
            $dkLen = $isSha1 ? 20 : 32;

            $userClean = str_replace(['=', ','], ['=3D', '=2C'], $this->username);
            $clientNonce = base64_encode(random_bytes(24));
            $clientFirstBare = "n={$userClean},r={$clientNonce}";
            $gs2Header = 'n,,';
            $firstPayload = $gs2Header . $clientFirstBare;

            $step1 = $this->command('admin', [
                'saslStart'     => 1,
                'mechanism'     => $mechanism,
                'payload'       => ['__bson_binary' => $firstPayload],
                'autoAuthorize' => 1,
            ]);

            if (empty($step1['ok'])) {
                throw new \RuntimeException("Fallo saslStart {$mechanism}: " . ($step1['errmsg'] ?? 'error'));
            }

            $convId = $step1['conversationId'];
            $serverFirst = (string)($step1['payload'] ?? '');
            $parsed = [];
            foreach (explode(',', $serverFirst) as $part) {
                $kv = explode('=', $part, 2);
                if (count($kv) === 2) {
                    $parsed[$kv[0]] = $kv[1];
                }
            }
            $rNonce = $parsed['r'] ?? '';
            $salt = base64_decode($parsed['s'] ?? '');
            $iterations = (int)($parsed['i'] ?? 0);

            if (strpos($rNonce, $clientNonce) !== 0 || $iterations < 1000) {
                throw new \RuntimeException("Desafío SCRAM inválido ({$mechanism}).");
            }

            $clientFinalWithoutProof = 'c=' . base64_encode($gs2Header) . ',r=' . $rNonce;
            $pwdDigest = $isSha1 ? md5($this->username . ':mongo:' . $this->password) : $this->password;
            $saltedPassword = hash_pbkdf2($algo, $pwdDigest, $salt, $iterations, $dkLen, true);
            $clientKey = hash_hmac($algo, 'Client Key', $saltedPassword, true);
            $storedKey = hash($algo, $clientKey, true);
            $authMessage = $clientFirstBare . ',' . $serverFirst . ',' . $clientFinalWithoutProof;
            $clientSignature = hash_hmac($algo, $authMessage, $storedKey, true);
            $clientProof = $clientKey ^ $clientSignature;
            $clientFinal = $clientFinalWithoutProof . ',p=' . base64_encode($clientProof);

            $step2 = $this->command('admin', [
                'saslContinue'   => 1,
                'conversationId' => $convId,
                'payload'        => ['__bson_binary' => $clientFinal],
            ]);

            if (empty($step2['ok'])) {
                throw new \RuntimeException("Autenticación Atlas rechazada ({$mechanism}): " . ($step2['errmsg'] ?? 'credenciales inválidas'));
            }

            if (empty($step2['done'])) {
                $step3 = $this->command('admin', [
                    'saslContinue'   => 1,
                    'conversationId' => $convId,
                    'payload'        => ['__bson_binary' => ''],
                ]);
                if (empty($step3['ok'])) {
                    throw new \RuntimeException("Fallo cierre SCRAM ({$mechanism}): " . ($step3['errmsg'] ?? ''));
                }
            }
        }

        public function command(string $db, array $cmd): array
        {
            $cmd['$db'] = $db;
            $bsonSection = self::encodeBsonDocument($cmd);
            $body = pack('VC', 0, 0) . $bsonSection;
            $totalLen = 16 + strlen($body);
            $reqId = $this->reqId++;
            $header = pack('VVVV', $totalLen, $reqId, 0, 2013);

            $this->writeAll($header . $body);

            $respHeader = $this->readExact(16);
            $hdr = unpack('Vlen/VreqId/VrespTo/VopCode', $respHeader);
            $payloadLen = (int)$hdr['len'] - 16;
            if ($payloadLen <= 0 || $payloadLen > 33554432) {
                throw new \RuntimeException('Respuesta BSON fuera de rango: ' . $payloadLen);
            }
            $respBody = $this->readExact($payloadLen);
            if ((int)$hdr['opCode'] !== 2013) {
                throw new \RuntimeException('OpCode MongoDB inesperado: ' . $hdr['opCode']);
            }
            $offset = 4;
            $kind = ord($respBody[$offset]);
            $offset++;
            if ($kind !== 0) {
                throw new \RuntimeException('Sección OP_MSG no soportada: ' . $kind);
            }
            $decoded = self::decodeBsonDocument($respBody, $offset);
            if (array_key_exists('ok', $decoded) && (float)$decoded['ok'] <= 0.0) {
                throw new \RuntimeException('MongoDB Atlas rechazó comando: ' . ($decoded['errmsg'] ?? 'error desconocido'));
            }
            if (!empty($decoded['writeErrors']) && is_array($decoded['writeErrors'])) {
                $firstErr = $decoded['writeErrors'][0]['errmsg'] ?? 'error de escritura BSON';
                throw new \RuntimeException('MongoDB Atlas writeError: ' . $firstErr);
            }
            return $decoded;
        }

        private function writeAll(string $buf): void
        {
            $len = strlen($buf);
            $sent = 0;
            while ($sent < $len) {
                $w = @fwrite($this->socket, substr($buf, $sent));
                if ($w === false || $w === 0) {
                    throw new \RuntimeException('Fallo de escritura en socket TLS MongoDB.');
                }
                $sent += $w;
            }
        }

        private function readExact(int $bytes): string
        {
            $buf = '';
            while (strlen($buf) < $bytes) {
                $chunk = @fread($this->socket, $bytes - strlen($buf));
                if ($chunk === false || $chunk === '') {
                    $meta = stream_get_meta_data($this->socket);
                    if (!empty($meta['timed_out'])) {
                        throw new \RuntimeException('Timeout esperando respuesta de MongoDB Atlas.');
                    }
                    throw new \RuntimeException('Socket TLS cerrado por MongoDB Atlas (verifique IP Whitelist en Network Access).');
                }
                $buf .= $chunk;
            }
            return $buf;
        }

        public static function encodeBsonDocument($assocOrObj): string
        {
            $arr = is_object($assocOrObj) ? get_object_vars($assocOrObj) : (array)$assocOrObj;
            $elements = '';
            foreach ($arr as $key => $val) {
                $elements .= self::encodeBsonElement((string)$key, $val);
            }
            $totalLen = 4 + strlen($elements) + 1;
            return pack('V', $totalLen) . $elements . "\x00";
        }

        private static function isSequentialList(array $arr): bool
        {
            if ($arr === []) {
                return true;
            }
            return array_keys($arr) === range(0, count($arr) - 1);
        }

        private static function encodeBsonElement(string $name, $val): string
        {
            $cName = $name . "\x00";
            if ($val === null) {
                return "\x0A" . $cName;
            }
            if (is_bool($val)) {
                return "\x08" . $cName . ($val ? "\x01" : "\x00");
            }
            if (is_int($val)) {
                if ($val >= -2147483648 && $val <= 2147483647) {
                    return "\x10" . $cName . pack('l', $val);
                }
                return "\x12" . $cName . pack('P', $val);
            }
            if (is_float($val)) {
                return "\x01" . $cName . pack('e', $val);
            }
            if (is_string($val)) {
                // Convertir fechas ISO UTC generadas por toBsonDate() cuando no hay ext-mongodb
                if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $val) && in_array($name, ['timestamp', 'fecha_creacion', 'fecha_despacho', 'fecha_lectura', 'fecha_resolucion'], true)) {
                    $ts = strtotime($val);
                    if ($ts !== false) {
                        return "\x09" . $cName . pack('P', $ts * 1000);
                    }
                }
                return "\x02" . $cName . pack('V', strlen($val) + 1) . $val . "\x00";
            }
            if (is_object($val)) {
                if (class_exists('MongoDB\\BSON\\UTCDateTime') && $val instanceof \MongoDB\BSON\UTCDateTime) {
                    return "\x09" . $cName . pack('P', (int)(string)$val);
                }
                return "\x03" . $cName . self::encodeBsonDocument($val);
            }
            if (is_array($val)) {
                if (count($val) === 1 && array_key_exists('__bson_binary', $val)) {
                    $bin = (string)$val['__bson_binary'];
                    return "\x05" . $cName . pack('V', strlen($bin)) . "\x00" . $bin;
                }
                if (count($val) === 1 && array_key_exists('__bson_utc_ms', $val)) {
                    return "\x09" . $cName . pack('P', (int)$val['__bson_utc_ms']);
                }
                if ($val === []) {
                    if (in_array($name, ['detalles', 'metadata', 'cambios', 'auditoria_diff', 'referencia_relacional', 'actor'], true)) {
                        return "\x03" . $cName . self::encodeBsonDocument([]);
                    }
                    return "\x04" . $cName . self::encodeBsonDocument([]);
                }
                if (self::isSequentialList($val)) {
                    $indexed = [];
                    foreach ($val as $i => $item) {
                        $indexed[(string)$i] = $item;
                    }
                    return "\x04" . $cName . self::encodeBsonDocument($indexed);
                }
                return "\x03" . $cName . self::encodeBsonDocument($val);
            }
            $str = (string)$val;
            return "\x02" . $cName . pack('V', strlen($str) + 1) . $str . "\x00";
        }

        public static function decodeBsonDocument(string $buf, int &$offset = 0): array
        {
            $docLen = unpack('Vlen', substr($buf, $offset, 4))['len'];
            $endOffset = $offset + $docLen;
            $offset += 4;
            $doc = [];

            while ($offset < $endOffset - 1) {
                $type = ord($buf[$offset]);
                $offset++;
                if ($type === 0) {
                    break;
                }
                $nullPos = strpos($buf, "\x00", $offset);
                $name = substr($buf, $offset, $nullPos - $offset);
                $offset = $nullPos + 1;
                $doc[$name] = self::decodeBsonValue($type, $buf, $offset);
            }
            $offset = $endOffset;
            return $doc;
        }

        private static function decodeBsonValue(int $type, string $buf, int &$offset)
        {
            switch ($type) {
                case 0x01:
                    $v = unpack('eval', substr($buf, $offset, 8))['val'];
                    $offset += 8;
                    return $v;
                case 0x02:
                case 0x0D:
                case 0x0E:
                    $len = unpack('Vlen', substr($buf, $offset, 4))['len'];
                    $offset += 4;
                    $s = substr($buf, $offset, $len - 1);
                    $offset += $len;
                    return $s;
                case 0x03:
                    return self::decodeBsonDocument($buf, $offset);
                case 0x04:
                    return array_values(self::decodeBsonDocument($buf, $offset));
                case 0x05:
                    $len = unpack('Vlen', substr($buf, $offset, 4))['len'];
                    $offset += 5;
                    $bin = substr($buf, $offset, $len);
                    $offset += $len;
                    return $bin;
                case 0x07:
                    $hex = bin2hex(substr($buf, $offset, 12));
                    $offset += 12;
                    return $hex;
                case 0x08:
                    $b = ord($buf[$offset]) !== 0;
                    $offset += 1;
                    return $b;
                case 0x09:
                    $ms = unpack('Pval', substr($buf, $offset, 8))['val'];
                    $offset += 8;
                    $sec = (int)floor($ms / 1000);
                    $dt = new \DateTime('@' . $sec);
                    $dt->setTimezone(new \DateTimeZone(date_default_timezone_get() ?: 'America/Mexico_City'));
                    return $dt->format('Y-m-d H:i:s');
                case 0x0A:
                case 0x06:
                    return null;
                case 0x10:
                    $v = unpack('lval', substr($buf, $offset, 4))['val'];
                    $offset += 4;
                    return $v;
                case 0x11:
                case 0x12:
                    $v = unpack('Pval', substr($buf, $offset, 8))['val'];
                    $offset += 8;
                    return $v;
                case 0x13:
                    $offset += 16;
                    return 0.0;
                default:
                    throw new \RuntimeException('Tipo BSON desconocido: 0x' . dechex($type));
            }
        }
    }

    class SigmurhPurePhpMongoCollection
    {
        /** @var SigmurhPurePhpMongoWireClient */
        private $wire;
        /** @var string */
        private $database;
        /** @var string */
        private $collection;

        public function __construct(SigmurhPurePhpMongoWireClient $wire, string $database, string $collection)
        {
            $this->wire = $wire;
            $this->database = $database;
            $this->collection = $collection;
        }

        public function createIndex(array $keys, array $options = []): string
        {
            $name = (string)($options['name'] ?? ('idx_' . implode('_', array_keys($keys))));
            $this->wire->command($this->database, [
                'createIndexes' => $this->collection,
                'indexes'       => [
                    array_merge(['key' => (object)$keys, 'name' => $name], $options),
                ],
            ]);
            return $name;
        }

        public function find(array $filter = [], array $options = []): array
        {
            $cmd = [
                'find'   => $this->collection,
                'filter' => (object)$filter,
            ];
            if (!empty($options['sort'])) {
                $cmd['sort'] = (object)$options['sort'];
            }
            if (!empty($options['limit'])) {
                $cmd['limit'] = (int)$options['limit'];
                $cmd['singleBatch'] = true;
            }
            if (!empty($options['projection'])) {
                $cmd['projection'] = (object)$options['projection'];
            }
            $res = $this->wire->command($this->database, $cmd);
            return is_array($res['cursor']['firstBatch'] ?? null) ? $res['cursor']['firstBatch'] : [];
        }

        public function findOne(array $filter = [], array $options = []): ?array
        {
            $options['limit'] = 1;
            $rows = $this->find($filter, $options);
            return $rows[0] ?? null;
        }

        public function updateOne(array $filter, array $update, array $options = []): SigmurhMongoWriteResult
        {
            $res = $this->wire->command($this->database, [
                'update'  => $this->collection,
                'updates' => [
                    [
                        'q'      => (object)$filter,
                        'u'      => (object)$update,
                        'upsert' => !empty($options['upsert']),
                        'multi'  => false,
                    ],
                ],
            ]);
            $upserted = !empty($res['upserted']) ? count($res['upserted']) : 0;
            $matched = (int)($res['n'] ?? 0) - $upserted;
            return new SigmurhMongoWriteResult($upserted, max(0, $matched));
        }

        public function updateMany(array $filter, array $update, array $options = []): SigmurhMongoWriteResult
        {
            $res = $this->wire->command($this->database, [
                'update'  => $this->collection,
                'updates' => [
                    [
                        'q'      => (object)$filter,
                        'u'      => (object)$update,
                        'upsert' => !empty($options['upsert']),
                        'multi'  => true,
                    ],
                ],
            ]);
            $upserted = !empty($res['upserted']) ? count($res['upserted']) : 0;
            $matched = (int)($res['n'] ?? 0) - $upserted;
            return new SigmurhMongoWriteResult($upserted, max(0, $matched));
        }

        public function deleteOne(array $filter): int
        {
            $res = $this->wire->command($this->database, [
                'delete'  => $this->collection,
                'deletes' => [
                    [
                        'q'     => (object)$filter,
                        'limit' => 1,
                    ],
                ],
            ]);
            return (int)($res['n'] ?? 0);
        }

        public function countDocuments(array $filter = []): int
        {
            $res = $this->wire->command($this->database, [
                'count' => $this->collection,
                'query' => (object)$filter,
            ]);
            return (int)($res['n'] ?? 0);
        }

        public function aggregate(array $pipeline): array
        {
            $normPipe = [];
            foreach ($pipeline as $stage) {
                if (isset($stage['$match']) && is_array($stage['$match'])) {
                    $stage['$match'] = (object)$stage['$match'];
                }
                if (isset($stage['$group']) && is_array($stage['$group'])) {
                    $stage['$group'] = (object)$stage['$group'];
                }
                if (isset($stage['$sort']) && is_array($stage['$sort'])) {
                    $stage['$sort'] = (object)$stage['$sort'];
                }
                $normPipe[] = (object)$stage;
            }
            $res = $this->wire->command($this->database, [
                'aggregate' => $this->collection,
                'pipeline'  => $normPipe,
                'cursor'    => (object)[],
            ]);
            return is_array($res['cursor']['firstBatch'] ?? null) ? $res['cursor']['firstBatch'] : [];
        }
    }
}
