<?php
declare(strict_types=1);

class FirebaseException extends RuntimeException
{
    /** @var string Firebase / Google error code, e.g. INVALID_LOGIN_CREDENTIALS, PERMISSION_DENIED */
    public string $fbCode;

    public function __construct(string $message, string $fbCode = '', int $httpStatus = 0)
    {
        parent::__construct($message, $httpStatus);
        $this->fbCode = $fbCode;
    }
}

/**
 * Minimal Firebase client using only the public REST APIs and the signed-in
 * user's ID token. No service account is used, so every Firestore read/write
 * is checked by firestore.rules exactly like the mobile app.
 */
class FirebaseClient
{
    private string $apiKey;
    private string $projectId;
    private string $authBase;
    private string $tokenBase;
    private string $firestoreBase;

    public function __construct(string $apiKey, string $projectId, string $authBase, string $tokenBase, string $firestoreBase)
    {
        $this->apiKey = $apiKey;
        $this->projectId = $projectId;
        $this->authBase = rtrim($authBase, '/');
        $this->tokenBase = rtrim($tokenBase, '/');
        $this->firestoreBase = rtrim($firestoreBase, '/');
    }

    // ------------------------------------------------------------------ Auth

    /** Email/password sign-in. Returns idToken, refreshToken, localId (uid), expiresIn. */
    public function signIn(string $email, string $password): array
    {
        $r = $this->request('POST', $this->authBase . '/accounts:signInWithPassword?key=' . rawurlencode($this->apiKey), [
            'email' => $email,
            'password' => $password,
            'returnSecureToken' => true,
        ]);
        return [
            'idToken' => $r['idToken'],
            'refreshToken' => $r['refreshToken'],
            'uid' => $r['localId'],
            'expiresIn' => (int) ($r['expiresIn'] ?? 3600),
        ];
    }

    public function refresh(string $refreshToken): array
    {
        $r = $this->request('POST', $this->tokenBase . '/token?key=' . rawurlencode($this->apiKey), [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
        ]);
        return [
            'idToken' => $r['id_token'],
            'refreshToken' => $r['refresh_token'],
            'expiresIn' => (int) ($r['expires_in'] ?? 3600),
        ];
    }

    // ------------------------------------------------------------- Firestore

    public function docName(string $path): string
    {
        return 'projects/' . $this->projectId . '/databases/(default)/documents/' . $path;
    }

    private function docsUrl(): string
    {
        return $this->firestoreBase . '/projects/' . rawurlencode($this->projectId) . '/databases/(default)/documents';
    }

    /** Returns decoded fields of a document, or null if it does not exist. */
    public function getDocument(string $path, string $idToken): ?array
    {
        try {
            $r = $this->request('GET', $this->docsUrl() . '/' . $path, null, $idToken);
        } catch (FirebaseException $e) {
            if ($e->getCode() === 404) {
                return null;
            }
            throw $e;
        }
        return self::decodeFields($r['fields'] ?? []);
    }

    /** Like getDocument() but also returns Firestore's updateTime (for safe updates). */
    public function getDocumentWithMeta(string $path, string $idToken): ?array
    {
        try {
            $r = $this->request('GET', $this->docsUrl() . '/' . $path, null, $idToken);
        } catch (FirebaseException $e) {
            if ($e->getCode() === 404) return null;
            throw $e;
        }
        return ['fields' => self::decodeFields($r['fields'] ?? []), 'updateTime' => (string) ($r['updateTime'] ?? '')];
    }

    /**
     * Lists every document in a collection (handles paging).
     * Returns [ docId => decodedFields ].
     */
    public function listDocuments(string $collectionPath, string $idToken, array $maskFields = []): array
    {
        $out = [];
        $pageToken = null;
        do {
            $q = 'pageSize=1000';
            foreach ($maskFields as $f) {
                $q .= '&mask.fieldPaths=' . rawurlencode($f);
            }
            if ($pageToken) {
                $q .= '&pageToken=' . rawurlencode($pageToken);
            }
            $r = $this->request('GET', $this->docsUrl() . '/' . $collectionPath . '?' . $q, null, $idToken);
            foreach ($r['documents'] ?? [] as $doc) {
                $id = substr($doc['name'], strrpos($doc['name'], '/') + 1);
                $out[$id] = self::decodeFields($doc['fields'] ?? []);
            }
            $pageToken = $r['nextPageToken'] ?? null;
        } while ($pageToken);
        return $out;
    }

    /** Atomic batch write (documents:commit). */
    public function commit(array $writes, string $idToken): void
    {
        if (!$writes) {
            return;
        }
        $this->request('POST', $this->docsUrl() . ':commit', ['writes' => $writes], $idToken);
    }

    // ---------------------------------------------------------- Value codec

    public static function encodeFields(array $data): array
    {
        $fields = [];
        foreach ($data as $k => $v) {
            $fields[$k] = self::encodeValue($v);
        }
        return $fields;
    }

    public static function encodeValue($v): array
    {
        if ($v === null) return ['nullValue' => null];
        if (is_bool($v)) return ['booleanValue' => $v];
        if (is_int($v)) return ['integerValue' => (string) $v];
        if (is_float($v)) return ['doubleValue' => $v];
        if (is_array($v)) {
            if (array_is_list($v)) {
                return ['arrayValue' => ['values' => array_map([self::class, 'encodeValue'], $v)]];
            }
            return ['mapValue' => ['fields' => self::encodeFields($v)]];
        }
        return ['stringValue' => (string) $v];
    }

    public static function decodeFields(array $fields): array
    {
        $out = [];
        foreach ($fields as $k => $v) {
            $out[$k] = self::decodeValue($v);
        }
        return $out;
    }

    public static function decodeValue(array $v)
    {
        if (array_key_exists('stringValue', $v)) return $v['stringValue'];
        if (array_key_exists('booleanValue', $v)) return (bool) $v['booleanValue'];
        if (array_key_exists('integerValue', $v)) return (int) $v['integerValue'];
        if (array_key_exists('doubleValue', $v)) return (float) $v['doubleValue'];
        if (array_key_exists('timestampValue', $v)) return $v['timestampValue'];
        if (array_key_exists('nullValue', $v)) return null;
        if (isset($v['mapValue'])) return self::decodeFields($v['mapValue']['fields'] ?? []);
        if (isset($v['arrayValue'])) return array_map([self::class, 'decodeValue'], $v['arrayValue']['values'] ?? []);
        return null;
    }

    // ---------------------------------------------------------------- HTTP

    private function request(string $method, string $url, ?array $body = null, ?string $idToken = null): array
    {
        $ch = curl_init($url);
        $headers = ['Accept: application/json'];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
        }
        if ($idToken !== null) {
            $headers[] = 'Authorization: Bearer ' . $idToken;
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 120,
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);

        if ($raw === false) {
            throw new FirebaseException('Could not reach Firebase: ' . $err, 'NETWORK', 0);
        }
        $json = json_decode((string) $raw, true);
        if ($status >= 400 || !is_array($json)) {
            $code = '';
            $msg = 'Firebase error (HTTP ' . $status . ')';
            if (is_array($json) && isset($json['error'])) {
                $e = $json['error'];
                if (is_array($e)) {
                    $code = (string) ($e['status'] ?? '');
                    $msg = (string) ($e['message'] ?? $msg);
                    if ($code === '' || $code === 'INVALID_ARGUMENT') {
                        // Identity Toolkit puts the useful code in "message"
                        $code = strtok($msg, ' :') ?: $code;
                    }
                } else {
                    $code = (string) $e;
                    $msg = (string) ($json['error_description'] ?? $e);
                }
            }
            throw new FirebaseException($msg, $code, $status);
        }
        return $json;
    }
}
