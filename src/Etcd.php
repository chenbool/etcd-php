<?php

declare(strict_types=1);

namespace chenbool\extra;

use GuzzleHttp\Client;

/**
 * Etcd 客户端类
 *
 * 提供服务注册、发现、KV 存储等功能
 * 使用 Etcd v3 HTTP API
 *
 * 使用示例:
 *   $etcd = new Etcd();
 *   $etcd->register('my-service', '127.0.0.1', 8080);
 *   $services = $etcd->discover('my-service');
 */
class Etcd
{
    private readonly Client $client;

    /**
     * 构造函数
     *
     * @param string $host Etcd 服务器地址，默认 127.0.0.1
     * @param int    $port Etcd 端口，默认 2379
     * @param string $prefix 服务注册 key 前缀，默认 /services/
     * @param int    $ttl 租约 TTL 秒数，默认 30
     */
    public function __construct(
        private string $host = '127.0.0.1',
        private int $port = 2379,
        private string $prefix = '/services/',
        private int $ttl = 30
    ) {
        $this->client = new Client([
            'base_uri' => "http://{$this->host}:{$this->port}/v3/",
            'timeout' => 5.0,
        ]);
    }

    /**
     * 注册服务到 Etcd
     *
     * 将服务信息存储到 Etcd，使用 TTL 租约实现自动过期
     * key 格式: /services/{serviceName}/{host}:{port}
     *
     * @param string $serviceName 服务名称
     * @param string $host        服务主机地址
     * @param int    $port        服务端口
     * @param array  $metadata    附加元数据
     * @return bool 注册成功返回 true
     */
    public function register(string $serviceName, string $host, int $port, array $metadata = []): bool
    {
        $key = $this->prefix . $serviceName . '/' . $host . ':' . $port;
        
        $value = json_encode([
            'host' => $host,
            'port' => $port,
            'metadata' => $metadata,
            'registered_at' => date('Y-m-d H:i:s'),
        ]);

        try {
            $this->put($key, $value, $this->ttl);
            return true;
        } catch (\Exception $e) {
            echo "[Etcd] Register failed: " . $e->getMessage() . "\n";
            return false;
        }
    }

    /**
     * 带回调的服务注册
     *
     * 在注册成功或失败时执行回调函数
     *
     * @param string    $serviceName 服务名称
     * @param string    $host        服务主机地址
     * @param int       $port        服务端口
     * @param array     $metadata    附加元数据
     * @param callable  $onSuccess   注册成功回调
     * @param callable  $onError     注册失败回调
     * @return bool 注册成功返回 true
     */
    public function registerWithCallback(
        string $serviceName,
        string $host,
        int $port,
        array $metadata = [],
        ?callable $onSuccess = null,
        ?callable $onError = null
    ): bool {
        try {
            $this->register($serviceName, $host, $port, $metadata);
            $onSuccess ? $onSuccess() : null;
            return true;
        } catch (\Exception $e) {
            $onError ? $onError($e) : null;
            return false;
        }
    }

    /**
     * 从 Etcd 注销服务
     *
     * 删除指定服务的注册信息
     *
     * @param string $serviceName 服务名称
     * @param string $host        服务主机地址
     * @param int    $port        服务端口
     * @return bool 注销成功返回 true
     */
    public function deregister(string $serviceName, string $host, int $port): bool
    {
        try {
            $this->delete($this->prefix . $serviceName . '/' . $host . ':' . $port);
            return true;
        } catch (\Exception $e) {
            echo "[Etcd] Deregister failed: " . $e->getMessage() . "\n";
            return false;
        }
    }

    /**
     * 发现服务 - 查询指定服务的所有实例
     *
     * 使用前缀匹配查询所有注册的服务实例
     *
     * @param string $serviceName 服务名称
     * @return array 服务实例列表，每项包含 host, port, metadata, registered_at
     */
    public function discover(string $serviceName): array
    {
        $key = $this->prefix . $serviceName . '/';

        try {
            $response = $this->client->post('kv/range', [
                'json' => [
                    'key' => base64_encode($key),
                    'range_end' => base64_encode($this->prefix . $serviceName . '0'),
                ]
            ]);

            $data = json_decode($response->getBody()->getContents(), true);
            
            return array_map(
                fn($item) => json_decode(base64_decode($item['value']), true),
                $data['kvs'] ?? []
            );
        } catch (\Exception $e) {
            echo "[Etcd] Discover failed: " . $e->getMessage() . "\n";
            return [];
        }
    }

    /**
     * 发现所有服务 - 获取所有已注册的服务
     *
     * 查询指定前缀下的所有服务，并按服务名分组
     *
     * @return array 所有服务列表，格式: ['serviceName' => [...instances]]
     */
    public function discoverAll(): array
    {
        try {
            $response = $this->client->post('kv/range', [
                'json' => [
                    'key' => base64_encode(rtrim($this->prefix, '/')),
                    'range_end' => base64_encode(rtrim($this->prefix, '/') . '0'),
                ]
            ]);

            $data = json_decode($response->getBody()->getContents(), true);
            
            $services = [];
            foreach ($data['kvs'] ?? [] as $item) {
                $value = json_decode(base64_decode($item['value']), true);
                $key = base64_decode($item['key']);
                $parts = explode('/', $key);
                $serviceName = $parts[2] ?? 'unknown';
                $services[$serviceName][] = $value;
            }
            
            return $services;
        } catch (\Exception $e) {
            echo "[Etcd] DiscoverAll failed: " . $e->getMessage() . "\n";
            return [];
        }
    }

    /**
     * 存储键值对到 Etcd（内部方法）
     *
     * @param string $key   键
     * @param string $value 值
     * @param int    $ttl   租约 TTL (0 表示无租约)
     */
    private function put(string $key, string $value, int $ttl = 0): void
    {
        $body = [
            'key' => base64_encode($key),
            'value' => base64_encode($value),
        ];

        if ($ttl > 0) {
            $leaseData = json_decode(
                $this->client->post('lease/grant', ['json' => ['TTL' => $ttl]])
                    ->getBody()->getContents(),
                true
            );
            $body['lease'] = $leaseData['ID'];
        }

        $this->client->post('kv/put', ['json' => $body]);
    }

    /**
     * 从 Etcd 删除键（内部方法）
     *
     * @param string $key 键
     */
    private function delete(string $key): void
    {
        $this->client->post('kv/delete', [
            'json' => ['key' => base64_encode($key)]
        ]);
    }

    /**
     * 调用远程服务
     *
     * 通过服务名发现服务，然后随机选择一个实例进行 HTTP 调用
     *
     * @param string $serviceName 服务名称
     * @param Request|string $request Request对象或路径
     * @param array $extraParams 额外参数
     * @return array ['success' => bool, 'data' => mixed, 'error' => string]
     */
    public function call(string $serviceName, $request = '', array $extraParams = []): array
    {
        $path = '';
        $params = [];
        
        if (is_object($request) && method_exists($request, 'get')) {
            $path = $request->get('path', '');
            $params = $request->all();
            unset($params['service'], $params['path']);
        } elseif (is_string($request)) {
            $path = $request;
        }
        
        $params = array_merge($params, $extraParams);
        
        $services = $this->discover($serviceName);
        
        if (empty($services)) {
            return ['success' => false, 'error' => "未找到服务: {$serviceName}"];
        }

        $service = $services[array_rand($services)];
        $target = "{$service['host']}:{$service['port']}";
        
        $query = http_build_query($params);
        $url = "http://{$target}/{$serviceName}{$path}" . ($query ? "?{$query}" : '');

        try {
            $body = (new Client(['timeout' => 5]))->post($url)->getBody()->getContents();
            return [
                'success' => true,
                'data' => [
                    'service' => $serviceName,
                    'target' => $target,
                    'response' => json_decode($body, true) ?? $body
                ]
            ];
        } catch (\Exception $e) {
            return ['success' => false, 'error' => $e->getMessage(), 'target' => $target];
        }
    }

    /**
     * 启动心跳（定时注册服务）
     *
     * 定时重新注册服务以保持租约有效
     *
     * @param array   $services  服务列表，每项需包含 name, host, port
     * @param int     $interval  心跳间隔（秒），默认 25
     * @param callable $onBeat    每次心跳成功的回调，参数为服务名
     */
    public function heartbeat(array $services, int $interval = 25, ?callable $onBeat = null): void
    {
        $call = function () use ($services, $onBeat) {
            foreach ($services as $service) {
                $result = $this->register(
                    $service['name'],
                    $service['host'],
                    $service['port'],
                    ['type' => 'heartbeat', 'time' => date('Y-m-d H:i:s')]
                );
                if ($result) {
                    $onBeat ? $onBeat($service['name']) : null;
                }
            }
        };

        if (class_exists('\Workerman\Timer')) {
            \Workerman\Timer::add($interval, $call);
            echo "[Etcd] Heartbeat started ({$interval}s)\n";
        } else {
            echo "[Etcd] Heartbeat not started: Timer class not found\n";
        }
    }

    /**
     * 解析请求参数
     *
     * 从 Request 对象或数组中解析 path 和 data
     *
     * @param mixed $request Request对象、数组或字符串
     * @return array ['path' => string, 'data' => array]
     */
    public static function parseRequest($request): array
    {
        $path = '/';
        $data = [];

        if (is_object($request)) {
            if (method_exists($request, 'path')) {
                $urlPath = $request->path();
                $serviceNameFromUrl = ltrim($urlPath, '/');
                $parts = explode('/', $serviceNameFromUrl, 2);
                $path = isset($parts[1]) && $parts[1] !== '' ? '/' . $parts[1] : '/';

                $data = (array) $request->get();
                $path = $data['path'] ?? $path;
                unset($data['path']);
            } elseif (method_exists($request, 'get')) {
                $path = $request->get('path', '/');
                $data = $request->all();
                unset($data['path']);
            }
        } elseif (is_array($request)) {
            $path = $request['path'] ?? '/';
            $data = $request['data'] ?? $request;
        }

        return ['path' => $path, 'data' => $data];
    }

    /**
     * 检查 Etcd 服务健康状态
     *
     * @return bool 服务健康返回 true，否则返回 false
     */
    public function getServiceHealth(): bool
    {
        try {
            $response = $this->client->post('health', [
                'json' => []
            ]);
            return $response->getStatusCode() === 200;
        } catch (\Exception $e) {
            echo "[Etcd] Health check failed: " . $e->getMessage() . "\n";
            return false;
        }
    }

    /**
     * 刷新单个租约
     *
     * 延长租约的 TTL 时间
     *
     * @param int $leaseId 租约 ID
     * @return bool 刷新成功返回 true
     */
    public function refreshLease(int $leaseId): bool
    {
        try {
            $this->client->post('lease/keepalive', [
                'json' => ['ID' => $leaseId]
            ]);
            return true;
        } catch (\Exception $e) {
            echo "[Etcd] Refresh lease failed: " . $e->getMessage() . "\n";
            return false;
        }
    }

    /**
     * 刷新所有服务租约
     *
     * 定时重新注册所有服务以刷新租约
     *
     * @param array $services  服务列表
     * @param int   $interval  刷新间隔（秒），默认 60
     */
    public function refreshAllServicesLease(array $services, int $interval = 60): void
    {
        $call = function () use ($services) {
            foreach ($services as $service) {
                $this->register(
                    $service['name'],
                    $service['host'],
                    $service['port'],
                    ['type' => 'refresh', 'time' => date('Y-m-d H:i:s')]
                );
            }
        };

        if (class_exists('\Workerman\Timer')) {
            \Workerman\Timer::add($interval, $call);
            echo "[Etcd] Refresh all services lease started ({$interval}s)\n";
        } else {
            $call();
        }
    }

    /**
     * 存储键值对（KV 操作）
     *
     * @param string $key     键
     * @param string $value   值
     * @param array  $options 选项，支持 lease（租约 ID）
     * @return bool 存储成功返回 true
     */
    public function kvPut(string $key, string $value, array $options = []): bool
    {
        try {
            $body = [
                'key' => base64_encode($key),
                'value' => base64_encode($value),
            ];

            if (isset($options['lease'])) {
                $body['lease'] = $options['lease'];
            }

            $this->client->post('kv/put', ['json' => $body]);
            return true;
        } catch (\Exception $e) {
            echo "[Etcd] Put failed: " . $e->getMessage() . "\n";
            return false;
        }
    }

    /**
     * 获取值（KV 操作）
     *
     * @param string $key     键
     * @param array  $options 选项，支持 revision（指定版本）
     * @return string|null 返回值，不存在返回 null
     */
    public function get(string $key, array $options = []): ?string
    {
        try {
            $body = [
                'key' => base64_encode($key),
            ];

            if (isset($options['revision'])) {
                $body['revision'] = $options['revision'];
            }

            $response = $this->client->post('kv/range', ['json' => $body]);
            $data = json_decode($response->getBody()->getContents(), true);

            if (empty($data['kvs'])) {
                return null;
            }

            return base64_decode($data['kvs'][0]['value']);
        } catch (\Exception $e) {
            echo "[Etcd] Get failed: " . $e->getMessage() . "\n";
            return null;
        }
    }

    /**
     * 获取所有键
     *
     * @return array 键列表
     */
    public function getAllKeys(): array
    {
        return $this->getKeysWithPrefix('/');
    }

    /**
     * 获取前缀匹配的键
     *
     * @param string $prefix 前缀
     * @return array 匹配的键列表
     */
    public function getKeysWithPrefix(string $prefix): array
    {
        try {
            $key = $prefix ?: '/';
            $rangeEnd = $prefix ? $this->getRangeEnd($prefix) : '';

            $response = $this->client->post('kv/range', [
                'json' => [
                    'key' => base64_encode($key),
                    'range_end' => base64_encode($rangeEnd),
                ]
            ]);

            $data = json_decode($response->getBody()->getContents(), true);

            return array_map(fn($item) => base64_decode($item['key']), $data['kvs'] ?? []);
        } catch (\Exception $e) {
            echo "[Etcd] GetKeysWithPrefix failed: " . $e->getMessage() . "\n";
            return [];
        }
    }

    /**
     * 计算前缀匹配的结束键（内部方法）
     *
     * @param string $prefix 前缀
     * @return string 结束键
     */
    private function getRangeEnd(string $prefix): string
    {
        if ($prefix === '') {
            return '';
        }
        $bytes = array_values(unpack('C*', $prefix));
        $bytes[count($bytes) - 1]++;
        return implode(array_map('chr', $bytes));
    }

    /**
     * 删除键（KV 操作）
     *
     * @param string $key     键
     * @param array  $options 选项，支持 range_end（范围删除）
     * @return bool 删除成功返回 true
     */
    public function del(string $key, array $options = []): bool
    {
        try {
            $body = [
                'key' => base64_encode($key),
            ];

            if (isset($options['range_end'])) {
                $body['range_end'] = base64_encode($options['range_end']);
            }

            $this->client->post('kv/delete', ['json' => $body]);
            return true;
        } catch (\Exception $e) {
            echo "[Etcd] Del failed: " . $e->getMessage() . "\n";
            return false;
        }
    }

    /**
     * 压缩存储
     *
     * 清理指定版本之前的历史数据，释放空间
     *
     * @param int $revision 要压缩到的版本号
     * @return bool 压缩成功返回 true
     */
    public function compaction(int $revision): bool
    {
        try {
            $this->client->post('kv/compaction', [
                'json' => [
                    'revision' => $revision,
                    'physical' => true,
                ]
            ]);
            return true;
        } catch (\Exception $e) {
            echo "[Etcd] Compaction failed: " . $e->getMessage() . "\n";
            return false;
        }
    }
}
