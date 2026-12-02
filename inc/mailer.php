<?php
/**
 * 极简 SMTP 邮件客户端（纯 PHP socket 实现，不依赖 composer / PHPMailer）
 * 支持 ssl(465) 与 starttls(587)，使用 AUTH LOGIN 认证。
 *
 * 用法：
 *   $m = new Mailer('smtp.qq.com', 465, 'ssl', 'user@qq.com', '授权码', '发件人名称');
 *   if (!$m->send('to@x.com', '主题', '<h1>HTML 正文</h1>')) echo $m->lastError;
 */
class Mailer
{
    public $host;
    public $port;
    public $secure;   // ssl | tls
    public $user;
    public $pass;
    public $fromName;
    public $lastError = '';
    private $sock = null;

    public function __construct($host, $port = 465, $secure = 'ssl', $user = '', $pass = '', $fromName = '')
    {
        $this->host     = $host;
        $this->port     = (int) $port;
        $this->secure   = strtolower((string) $secure);
        $this->user     = $user;
        $this->pass     = $pass;
        $this->fromName = $fromName;
    }

    /** 读取一行完整 SMTP 响应（自动处理多行 250-xxx） */
    private function read()
    {
        $data = '';
        if (!$this->sock) return $data;
        while (!feof($this->sock)) {
            $line = fgets($this->sock, 2048);
            if ($line === false) break;
            $data .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') break;
        }
        return $data;
    }

    /** 发送一条命令并校验期望返回码 */
    private function cmd($cmd, $expect)
    {
        if (!$this->sock) return -1;
        fwrite($this->sock, $cmd . "\r\n");
        $resp = $this->read();
        $code = (int) substr($resp, 0, 3);
        if ($code !== (int) $expect) {
            $this->lastError = 'SMTP 命令失败：' . $cmd . ' → ' . trim($resp);
        }
        return $code;
    }

    private function close()
    {
        if ($this->sock) {
            @fclose($this->sock);
            $this->sock = null;
        }
    }

    private function connect()
    {
        $prefix = ($this->secure === 'ssl') ? 'ssl://' : '';
        $ctx = stream_context_create(['ssl' => [
            'verify_peer'       => false,
            'verify_peer_name'  => false,
            'allow_self_signed' => true,
        ]]);
        $errno = 0;
        $errstr = '';
        $sock = @stream_socket_client(
            $prefix . $this->host . ':' . $this->port,
            $errno,
            $errstr,
            20,
            STREAM_CLIENT_CONNECT,
            $ctx
        );
        if (!$sock) {
            $this->lastError = "无法连接 {$this->host}:{$this->port} — {$errstr} ({$errno})";
            return false;
        }
        $this->sock = $sock;
        stream_set_timeout($this->sock, 20);
        $greet = $this->read();
        if (strpos($greet, '220') !== 0) {
            $this->lastError = 'SMTP 服务器未就绪：' . trim($greet);
            $this->close();
            return false;
        }
        return true;
    }

    /** RFC2047 编码非 ASCII 的头部字段 */
    private function encodeHeader($s)
    {
        $s = (string) $s;
        if (preg_match('/[^\x20-\x7E]/', $s)) {
            return '=?UTF-8?B?' . base64_encode($s) . '?=';
        }
        return $s;
    }

    /**
     * 发送一封 HTML 邮件。
     * @return bool 成功返回 true，失败时 lastError 记录原因
     */
    public function send($to, $subject, $html, $toName = '')
    {
        $this->lastError = '';
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            $this->lastError = '收件人邮箱地址不合法';
            return false;
        }
        if ($this->user === '' || $this->pass === '') {
            $this->lastError = '未配置发信邮箱或授权码';
            return false;
        }
        if (!function_exists('stream_socket_client')) {
            $this->lastError = 'PHP 未启用 stream_socket_client 函数';
            return false;
        }
        if (!$this->connect()) return false;

        $hostName = gethostname() ?: 'localhost';
        if ($this->cmd('EHLO ' . $hostName, 250) !== 250) { $this->close(); return false; }

        // STARTTLS（587 常用）
        if ($this->secure === 'tls') {
            if ($this->cmd('STARTTLS', 220) !== 220) { $this->close(); return false; }
            $ok = @stream_socket_enable_crypto($this->sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            if (!$ok) {
                $this->lastError = 'STARTTLS 加密握手失败';
                $this->close();
                return false;
            }
            if ($this->cmd('EHLO ' . $hostName, 250) !== 250) { $this->close(); return false; }
        }

        // AUTH LOGIN
        if ($this->cmd('AUTH LOGIN', 334) !== 334) { $this->close(); return false; }
        if ($this->cmd(base64_encode($this->user), 334) !== 334) { $this->close(); return false; }
        fwrite($this->sock, base64_encode($this->pass) . "\r\n");
        $resp = $this->read();
        if ((int) substr($resp, 0, 3) !== 235) {
            $this->lastError = '邮箱认证失败，请检查授权码是否正确：' . trim($resp);
            $this->close();
            return false;
        }

        $from = $this->user;
        if ($this->cmd('MAIL FROM:<' . $from . '>', 250) !== 250) { $this->close(); return false; }
        if ($this->cmd('RCPT TO:<' . $to . '>', 250) !== 250) { $this->close(); return false; }
        if ($this->cmd('DATA', 354) !== 354) { $this->close(); return false; }

        $headers   = [];
        $headers[] = 'From: ' . $this->encodeHeader($this->fromName ?: $from) . ' <' . $from . '>';
        $headers[] = 'To: ' . ($toName !== '' ? $this->encodeHeader($toName) . ' ' : '') . '<' . $to . '>';
        $headers[] = 'Subject: ' . $this->encodeHeader($subject);
        $headers[] = 'Date: ' . date('r');
        $headers[] = 'MIME-Version: 1.0';
        $headers[] = 'Content-Type: text/html; charset=UTF-8';
        $headers[] = 'Content-Transfer-Encoding: base64';
        $headers[] = 'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $hostName . '>';

        $body = chunk_split(base64_encode($html), 76, "\r\n");
        $data = implode("\r\n", $headers) . "\r\n\r\n" . $body;
        // 正文行首的 "." 需要转义（SMTP 规则）
        $data = preg_replace('/^\./m', '..', $data);

        fwrite($this->sock, $data . "\r\n.\r\n");
        $resp = $this->read();
        $code = (int) substr($resp, 0, 3);
        $this->cmd('QUIT', 221);
        $this->close();
        if ($code !== 250) {
            $this->lastError = '邮件被服务器拒收：' . trim($resp);
            return false;
        }
        return true;
    }
}
