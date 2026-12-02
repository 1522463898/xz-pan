<?php
/**
 * WebDAV 客户端（用于对接 OpenList）
 * 仅做「代理」，文件不落本机，全部读写在 OpenList 侧。
 */

class WebDAV {
    public $base;      // 完整地址，如 https://x/dav
    public $basePath;  // 路径部分，如 /dav
    public $user;
    public $pass;
    public $lastError = '';

    public function __construct($url, $user, $pass) {
        $this->base = rtrim($url, '/');
        $this->user = $user;
        $this->pass = $pass;
        $p = parse_url($this->base, PHP_URL_PATH);
        $this->basePath = rtrim($p ? $p : '', '/');
    }

    /** 把相对路径按段做 URL 编码（保留 /） */
    private function enc($rel) {
        $rel = ltrim(str_replace('\\', '/', (string)$rel), '/');
        if ($rel === '') return '';
        $parts = explode('/', $rel);
        return implode('/', array_map('rawurlencode', $parts));
    }

    /** 相对路径 -> 完整 URL */
    public function full($rel) {
        $e = $this->enc($rel);
        return $this->base . '/' . $e;
    }

    /** 绝对 href -> 相对 basePath 的路径 */
    public function rel($href) {
        $href = urldecode($href);
        if ($this->basePath !== '' && strpos($href, $this->basePath) === 0) {
            $href = substr($href, strlen($this->basePath));
        }
        return ltrim($href, '/');
    }

    private function curl($method, $url, $opts = []) {
        if (!function_exists('curl_init')) {
            $this->lastError = 'PHP 未启用 curl 扩展';
            return [0, '', $this->lastError];
        }
        $ch = curl_init($url);
        $headers = $opts['headers'] ?? [];
        $headers[] = 'Authorization: Basic ' . base64_encode($this->user . ':' . $this->pass);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_TIMEOUT => 600,
            CURLOPT_CONNECTTIMEOUT => 20,
        ]);
        // 注意：设置了 open_basedir 的服务器（宝塔/虚拟主机常见）不允许 FOLLOWLOCATION，
        // 直接设置会每次都抛 Warning，警告文字会污染 JSON 响应（前端就报「返回非 JSON」）。
        if (ini_get('open_basedir') === '' || ini_get('open_basedir') === false) {
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_MAXREDIRS, 5);
        }
        if (isset($opts['body'])) curl_setopt($ch, CURLOPT_POSTFIELDS, $opts['body']);
        if (isset($opts['file'])) {
            curl_setopt($ch, CURLOPT_PUT, true);
            curl_setopt($ch, CURLOPT_INFILE, $opts['file']);
            curl_setopt($ch, CURLOPT_INFILESIZE, $opts['size']);
        }
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        if ($err !== '') $this->lastError = $err;
        return [$code, $resp, $err];
    }

    /** 列出目录。返回 ['code'=>int,'items'=>[...]] */
    public function propfind($rel, $depth = 1) {
        $body = '<?xml version="1.0"?><D:propfind xmlns:D="DAV:">' .
                '<D:prop><D:displayname/><D:resourcetype/><D:getcontentlength/>' .
                '<D:getlastmodified/><D:getcontenttype/></D:prop></D:propfind>';
        list($code, $resp) = $this->curl('PROPFIND', $this->full($rel), [
            'headers' => ["Depth: $depth", 'Content-Type: application/xml'],
            'body' => $body,
        ]);
        if ($code != 207) return ['code' => $code, 'items' => []];
        return ['code' => $code, 'items' => $this->parse($resp, $rel, true)];
    }

    /**
     * 取单个条目的元信息（含自身）。返回 ['rel','name','isDir','size','mtime'] 或 null。
     */
    public function stat($rel) {
        $body = '<?xml version="1.0"?><D:propfind xmlns:D="DAV:">' .
                '<D:prop><D:displayname/><D:resourcetype/><D:getcontentlength/>' .
                '<D:getlastmodified/></D:prop></D:propfind>';
        list($code, $resp) = $this->curl('PROPFIND', $this->full($rel), [
            'headers' => ['Depth: 0', 'Content-Type: application/xml'],
            'body' => $body,
        ]);
        if ($code != 207) return null;
        $items = $this->parse($resp, $rel, false);
        return $items[0] ?? null;
    }

    /** 目录是否存在 */
    public function exists($rel) {
        return $this->stat($rel) !== null;
    }

    /**
     * 解析 PROPFIND 返回的 DAV XML（正则方式，避免 SimpleXML 命名空间差异）。
     * $skipSelf=true 时跳过代表目录自身的那条 response（列表用）；
     * depth-0 查询需要自身信息时传 false。
     */
    private function parse($xml, $baseRel, $skipSelf = true) {
        $out = [];
        $self = rtrim(ltrim(str_replace('\\', '/', (string)$baseRel), '/'), '/');
        if (!preg_match_all('#<D:response>(.*?)</D:response>#s', $xml, $m)) {
            // 兼容部分服务器不加 D: 前缀的情况
            if (!preg_match_all('#<response[^>]*>(.*?)</response>#s', $xml, $m)) return $out;
        }
        foreach ($m[1] as $block) {
            if (!preg_match('#<[A-Za-z]*:?href>(.*?)</[A-Za-z]*:?href>#s', $block, $h)) continue;
            $href = htmlspecialchars_decode($h[1], ENT_XML1);
            $rel = $this->rel($href);
            if ($skipSelf && rtrim($rel, '/') === $self) continue; // 跳过自身
            $isDir = (stripos($block, '<D:collection') !== false) || (stripos($block, ':collection') !== false);
            preg_match('#<[A-Za-z]*:?displayname>(.*?)</[A-Za-z]*:?displayname>#s', $block, $dn);
            $name = isset($dn[1]) ? htmlspecialchars_decode($dn[1], ENT_XML1) : '';
            preg_match('#<[A-Za-z]*:?getcontentlength>(.*?)</[A-Za-z]*:?getcontentlength>#s', $block, $cl);
            $size = (int)($cl[1] ?? 0);
            preg_match('#<[A-Za-z]*:?getlastmodified>(.*?)</[A-Za-z]*:?getlastmodified>#s', $block, $lm);
            $mtime = strtotime($lm[1] ?? '') ?: 0;
            if ($name === '') $name = basename(rtrim($rel, '/'));
            $out[] = [
                'rel' => $rel,
                'name' => $name,
                'isDir' => $isDir,
                'size' => $size,
                'mtime' => $mtime,
                'type' => '',
            ];
        }
        return $out;
    }

    public function mkcol($rel) {
        list($code) = $this->curl('MKCOL', $this->full($rel), []);
        return $code;
    }

    public function delete($rel) {
        list($code) = $this->curl('DELETE', $this->full($rel), []);
        return $code;
    }

    public function move($rel, $destRel, $overwrite = true) {
        list($code) = $this->curl('MOVE', $this->full($rel), [
            'headers' => [
                'Destination: ' . $this->full($destRel),
                'Overwrite: ' . ($overwrite ? 'T' : 'F'),
            ],
        ]);
        return $code;
    }

    public function copy($rel, $destRel, $overwrite = true) {
        list($code) = $this->curl('COPY', $this->full($rel), [
            'headers' => [
                'Destination: ' . $this->full($destRel),
                'Overwrite: ' . ($overwrite ? 'T' : 'F'),
            ],
        ]);
        return $code;
    }

    /** 上传本地文件到 rel */
    public function putFile($rel, $filepath, $size) {
        $fp = fopen($filepath, 'rb');
        if (!$fp) return 0;
        list($code) = $this->curl('PUT', $this->full($rel), [
            'headers' => ['Expect:'],
            'file' => $fp,
            'size' => $size,
        ]);
        fclose($fp);
        return $code;
    }

    /**
     * 确保目录存在：逐级创建多级目录。
     * 依据 OpenList 实测返回码：201=新建成功，405=已存在，409=父目录缺失。
     * @return bool
     */
    public function ensureDir($rel) {
        $rel = trim(str_replace('\\', '/', (string)$rel), '/');
        if ($rel === '') return true;
        $seg = '';
        foreach (explode('/', $rel) as $part) {
            if ($part === '') continue;
            $seg = ($seg === '') ? $part : $seg . '/' . $part;
            $code = $this->mkcol($seg . '/');
            if ($code == 201 || $code == 405 || $code == 301 || $code == 302) continue;
            // 兜底：有些服务端返回其它码但目录其实已存在
            if ($this->propfind($seg, 0)['code'] == 207) continue;
            $this->lastError = "创建目录失败：{$seg} → HTTP {$code}";
            return false;
        }
        return true;
    }

    /** 递归统计某目录占用字节数（带保护上限） */
    public function size($rel, &$guard = 0) {
        $guard++;
        if ($guard > 8000) return 0;
        $total = 0;
        $r = $this->propfind($rel, 1);
        foreach ($r['items'] as $it) {
            if ($it['isDir']) $total += $this->size($it['rel'], $guard);
            else $total += $it['size'];
        }
        return $total;
    }

    /**
     * 把文件流式输出给浏览器（支持 Range，便于视频拖拽）。
     * $inline=true 用于在线预览，false 用于下载。
     */
    public function stream($rel, $inline, $filename) {
        while (@ob_end_flush()) {}
        $url = $this->full($rel);
        $ch = curl_init($url);
        // ★ 这里必须自己带上鉴权头！私有 curl() 才会自动加，
        //   而本方法自建连接，早期漏了 Authorization → OpenList 一律返回 401，
        //   导致「文件下载 / 在线预览 / 分享里的文件」全部打不开。
        $reqH = ['Authorization: Basic ' . base64_encode($this->user . ':' . $this->pass)];
        if (isset($_SERVER['HTTP_RANGE'])) $reqH[] = 'Range: ' . $_SERVER['HTTP_RANGE'];

        $upCode = 0;
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => 'GET',
            CURLOPT_HTTPHEADER => $reqH,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_TIMEOUT => 600,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use ($inline, $filename, &$upCode) {
                $l = trim($line);
                if ($l === '') return strlen($line);
                if (preg_match('/^HTTP\//i', $l)) {
                    $upCode = (int)substr($l, 9, 3);
                    // 只对真正的成功响应设置头；3xx 交给 curl 跟随，4xx/5xx 稍后统一报错
                    if ($upCode >= 200 && $upCode < 300) {
                        http_response_code($upCode);
                        header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') .
                            '; filename="' . rawurlencode($filename) . '"');
                    }
                    return strlen($line);
                }
                if ($upCode < 200 || $upCode >= 300) return strlen($line); // 错误响应不转发头
                if (stripos($l, 'content-type:') === 0) { header('Content-Type: ' . trim(substr($l, 13))); return strlen($line); }
                if (stripos($l, 'content-length:') === 0) { header('Content-Length: ' . trim(substr($l, 15))); return strlen($line); }
                if (stripos($l, 'content-range:') === 0) { header('Content-Range: ' . trim(substr($l, 14))); return strlen($line); }
                if (stripos($l, 'accept-ranges:') === 0) { header('Accept-Ranges: ' . trim(substr($l, 13))); return strlen($line); }
                if (stripos($l, 'last-modified:') === 0) { header('Last-Modified: ' . trim(substr($l, 13))); return strlen($line); }
                if (stripos($l, 'etag:') === 0) { header('ETag: ' . trim(substr($l, 5))); return strlen($line); }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$upCode) {
                if ($upCode >= 200 && $upCode < 300) echo $chunk;
                return strlen($chunk);
            },
        ]);
        // open_basedir 环境下不允许 FOLLOWLOCATION（会抛 Warning 污染响应）
        if (ini_get('open_basedir') === '' || ini_get('open_basedir') === false) {
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_MAXREDIRS, 5);
        }
        curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);

        // 上游出错时给一段可读的信息，而不是把 401/500 原样丢给浏览器
        if ($upCode < 200 || $upCode >= 300) {
            if (!headers_sent()) http_response_code($upCode ?: 502);
            if (!headers_sent()) header('Content-Type: text/plain; charset=utf-8');
            echo "文件读取失败（HTTP " . ($upCode ?: '连接失败') . "）\n";
            if ($err !== '') echo "curl 错误：{$err}\n";
            echo "路径：{$rel}\n";
        }
        exit;
    }
}
