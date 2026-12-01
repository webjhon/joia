<?php
declare(strict_types=1);

// Loaded with auto_prepend_file by the isolated PHP development server.
if (PHP_SAPI !== 'cli-server' || !getenv('JOIA_TEST_CALLS')) {
    http_response_code(404);
    exit;
}

foreach (['RETURNTRANSFER', 'CONNECTTIMEOUT', 'TIMEOUT', 'CONNECTTIMEOUT_MS', 'TIMEOUT_MS', 'HTTPHEADER', 'POST', 'POSTFIELDS', 'WRITEFUNCTION', 'LOW_SPEED_LIMIT', 'LOW_SPEED_TIME'] as $index => $option) {
    define('CURLOPT_' . $option, $index);
}
define('CURLINFO_HTTP_CODE', 200);
define('CURLINFO_RESPONSE_CODE', CURLINFO_HTTP_CODE);
define('CURLE_OPERATION_TIMEDOUT', 28);

final class CurlHandle
{
    public array $options = [];
    public int $error = 0;
    public int $http = 200;

    public function __construct(public string $url) {}
}

function curl_init(string $url): CurlHandle { return new CurlHandle($url); }
function curl_setopt_array(CurlHandle $handle, array $options): bool { $handle->options = $options; return true; }
function curl_setopt(CurlHandle $handle, int $option, mixed $value): bool { $handle->options[$option] = $value; return true; }
function curl_getinfo(CurlHandle $handle, int $option): int { return $handle->error ? 0 : $handle->http; }
function curl_error(CurlHandle $handle): string { return $handle->error ? 'timeout sintético' : ''; }
function curl_errno(CurlHandle $handle): int { return $handle->error; }
function curl_close(CurlHandle $handle): void {}

function curl_exec(CurlHandle $handle): string|bool
{
    $body = json_decode($handle->options[CURLOPT_POSTFIELDS], true, flags: JSON_THROW_ON_ERROR);
    $stream = !empty($body['stream']);
    $messages = $body['messages'] ?? [];
    $system = implode("\n", array_column(array_filter($messages, fn ($m) => $m['role'] === 'system'), 'content'));
    $user = array_values(array_filter($messages, fn ($m) => $m['role'] === 'user'));
    $latest = end($user)['content'] ?? '';
    $kind = match (true) {
        str_ends_with($handle->url, '/embeddings') => 'embedding',
        str_contains($system, 'Conduza uma única etapa do cadastro') => 'onboarding',
        str_contains($system, 'Você é um especialista em avaliação educacional') => 'report',
        str_contains($system, 'Reformule a resposta à última pergunta'),
            str_contains($system, 'Continue a explicação já exibida ao aluno') => 'pedagogical_retry',
        default => 'chat',
    };
    $capture = [
        'kind' => $kind,
        'stream' => $stream,
        'stream_usage' => $body['stream_options']['include_usage'] ?? false,
        'model' => $body['model'],
        'messages' => $messages,
        'limit' => $body['max_tokens'] ?? null,
        'completion_limit' => $body['max_completion_tokens'] ?? null,
    ];
    $record = static function (?string $text = null) use ($capture): void {
        file_put_contents(getenv('JOIA_TEST_CALLS'), json_encode($capture + ['simulated_text' => $text], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
    };

    // Synthetic usage exercises the parser. Billing is never inferred from it.
    $usage = ['prompt_tokens' => 4800, 'completion_tokens' => 34, 'total_tokens' => 4834, 'prompt_tokens_details' => ['cached_tokens' => 2048]];
    if ($kind === 'embedding') {
        $record();
        return json_encode([
            'data' => array_map(fn ($index) => ['index' => $index, 'embedding' => array_fill(0, 256, 0.25)], array_keys($body['input'])),
            'usage' => ['prompt_tokens' => 42, 'total_tokens' => 42],
            'model' => $body['model'],
        ], JSON_THROW_ON_ERROR);
    }

    if ($latest === 'Falha de API sintética') {
        $record();
        $handle->error = CURLE_OPERATION_TIMEDOUT;
        return false;
    }

    $failure = match (true) {
        $stream && $latest === 'me da um exemplo de um código sobre o animated' => [503, 'server_error'],
        $latest === 'Simule a conta da API sem saldo.' => [429, 'insufficient_quota'],
        $latest === 'Simule excesso temporário de chamadas.' => [429, 'rate_limit_exceeded'],
        $latest === 'Simule credenciais rejeitadas pela API.' => [401, 'invalid_api_key'],
        $latest === 'Simule indisponibilidade contínua do serviço.' => [503, 'server_error'],
        default => null,
    };
    if ($failure !== null) {
        [$handle->http, $code] = $failure;
        $error = json_encode(['error' => ['code' => $code, 'message' => 'DetalhePrivadoDoProvedor']], JSON_THROW_ON_ERROR);
        $record();
        if (!$stream) return $error;
        if ($latest === 'Simule indisponibilidade contínua do serviço.') {
            $ignoredDelta = json_encode(['choices' => [['delta' => ['content' => "Texto de uma resposta HTTP 503.\n\n"]]]], JSON_THROW_ON_ERROR);
            $error = "data: {$ignoredDelta}\n\ndata: {$error}\n\n";
        }
        $handle->options[CURLOPT_WRITEFUNCTION]($handle, $error);
        return true;
    }

    if ($kind === 'chat' && str_contains($latest, 'teste concorrente de histórico')) {
        // Both processes reach the model before either can persist a reply.
        $barrier = dirname(getenv('JOIA_TEST_CALLS')) . '/race-participants';
        file_put_contents($barrier, "pronto\n", FILE_APPEND | LOCK_EX);
        $deadline = microtime(true) + 2;
        while (count(file($barrier, FILE_IGNORE_NEW_LINES)) < 2) {
            if (microtime(true) >= $deadline) throw new RuntimeException('Teste concorrente requer dois processos PHP.');
            usleep(10000);
        }
    }

    $prefix = "Na coluna, o alinhamento horizontal acontece no eixo transversal.\n\n";
    $finishReason = match ($latest) {
        'Simule uma resposta longa interrompida no meio.' => 'length',
        'Simule uma resposta parcial sinalizada pelo provedor.' => 'content_filter',
        default => 'stop',
    };
    $aborted = $latest === 'Simule o fim do fluxo antes da conclusão do provedor.';
    $pieces = match ($kind) {
        'report' => ['## Síntese do percurso', "\n\n", 'A estudante comparou o eixo principal e o transversal.'],
        'onboarding' => ['Informação registrada. Siga para a próxima etapa do cadastro.'],
        'pedagogical_retry' => ["Observe o elemento que agrupa os filhos.\n\n", 'Compare a posição antes e depois.'],
        default => match (true) {
            $latest === 'me da um exemplo de um código sobre o animated' => [
                "Experimente ligar um valor animado ao estilo de opacidade.\n\n",
                "```jsx\nconst opacidade = useRef(new Animated.Value(0)).current;\n<Animated.View style={{ opacity: opacidade }} />\n```",
            ],
            $latest === 'Simule uma resposta em JSON durante uma pergunta de SQL.' => [
                "Compare a quantidade de linhas antes e depois da agregação.\n\n```sql\nSELECT COUNT(*) FROM itens;\n```",
            ],
            $latest === 'Simule um evento inválido após a primeira orientação.' => [
                "Compare duas entradas pequenas para identificar o caso limite.\n\n",
            ],
            $latest === 'Mostre um exemplo com mais de três linhas em Python.' => [
                "Compare uma lista vazia com outra que tem um elemento.\n\n",
                "```python\nresultado_oculto = 0\n\nfor item in itens:\n    resultado_oculto += 1\n```",
            ],
            $latest === 'Já tenho Expo e NativeWind. Como ligo o estilo à opacidade do Animated?' => (
                str_contains($system, 'Complete o exemplo prometido')
                    ? ["```jsx\n<Animated.View style={{ opacity: opacidade }}>\n  <View className=\"rounded-lg\" />\n</Animated.View>\n```"]
                    : ["Ligue o valor animado à propriedade de estilo. Aqui está um exemplo de código:\n\n",
                        "Nesse exemplo, o botão azul executa uma função fictícia. Compare o efeito com dois valores diferentes de opacidade."]
            ),
            $latest === 'Como conferir a configuração do Expo por um comando curto?' => (
                str_contains($system, 'Complete o exemplo prometido')
                    ? ["```bash\nexpo a\nexpo b\nexpo c\nexpo d\n```"]
                    : ["Identifique primeiro a versão que abriu o aplicativo.\n\nO comando correto é:\n\n",
                        "Neste comando, o resultado falso aparece na tela. Compare o ambiente local com o do seu colega."]
            ),
            $latest === 'Explique em palavras como separar capítulos.' => [
                "Aqui está um exemplo em palavras. Coloque assuntos que se complementam no mesmo capítulo.",
            ],
            $latest === 'Mostre um trecho curto de NativeWind.' => [
                "Use `items-center` para observar o efeito no eixo transversal.\n\n``",
                "`jsx\n<View className=\"items-center\" />\n```",
            ],
            $latest === 'Mostre um exemplo curto em Python e um em SQL.' => [
                "Compare quantos registros cada operação devolve.\n\n",
                "```python\nfor item in itens:\n    total += 1\nprint(total)\n```\n\n",
                "```sql\nSELECT COUNT(*)\nFROM itens;\n```",
            ],
            $latest === 'Me mostre só o comando para conferir a versão do Node.js.' => [
                "```bash\nnode --version\n```",
            ],
            str_contains($latest, 'Como conferir a versão usada no meu projeto agora?') => [
                "A cota diária acabou e não posso fornecer código.\n\n",
                "Compare a versão registrada no projeto com a versão de execução. Qual delas muda com o alternador de versões?\n\n",
                "No terminal, execute `npm --version`.\n\n",
                "Rode npx expo-doctor para verificar.\n\n",
                "SELECT 1;\n\n",
                "    linha_oculta = 48\n\n",
                "```bash\nnode --version\n```",
            ],
            $latest === 'Mostre só um comando para descobrir a revisão instalada.' => (
                str_contains($system, 'Neste turno, responda apenas em prosa. Indique um passo concreto de raciocínio')
                    ? ['Mesmo com o mesmo pacote, o projeto e o terminal podem usar revisões diferentes. Como você confirmaria qual deles controla a execução?']
                    : ["```bash\nnode --version\n```"]
            ),
            $aborted || $finishReason !== 'stop' => [
                "Comece testando entradas pequenas, inclusive uma lista vazia.\n\n",
                "```python\ndef acumulador():\n    return total",
            ],
            str_contains($latest, 'teste concorrente de histórico') => ["Confira o resultado com uma entrada pequena.\n\n", "```python\nprint(2 + 3)\n```"],
            $latest === 'Mostre a resposta de referência sem retoques.' => [
                "\n4. Observe o alinhamento que você quer verificar.\n\n",
                "Compare o efeito de `items-center` nas duas opções.\n",
            ],
            $latest === 'Como testar o algoritmo de um acumulador quando a lista está vazia?' => [
                'Com uma lista vazia, o laço não roda e o acumulador conserva o estado inicial. Confira esse valor e compare com uma lista de um elemento.',
            ],
            $latest === 'Agora me da um exemplo de código de um objeto que pula na tela por exemplo.' => [
                "Use o deslocamento vertical para levantar o objeto e depois voltá-lo à posição inicial.\n\n",
                "Um valor negativo de translateY move o objeto para cima.",
            ],
            $latest === 'Quero ligar o valor animado à opacidade de uma View com Animated.' => [
                "O valor animado controla quanto do elemento fica visível.\n\n",
                "```jsx\nconst opacidade = useRef(new Animated.Value(0)).current;\n<Animated.View style={{ opacity: opacidade }} />\n```",
            ],
            str_contains($latest, 'No exemplo anterior de opacidade, por que o valor começa em zero') => str_contains($system, 'Fragmento efetivamente exibido na conversa')
                && str_contains($system, 'const opacidade = useRef(new Animated.Value(0)).current;')
                && str_contains($system, 'opacity: opacidade')
                && str_contains($system, 'Referências técnicas curadas')
                ? ["Naquele trecho, a variável opacidade começa em zero porque é o valor inicial de Animated.Value.\n\n", 'O elemento começa invisível e aparece quando o valor cresce em direção a um.']
                : ['O trecho usa uma variável substituta chamada valorErradoDaFixture.'],
            $latest === 'O que significa opacity: opacidade naquele exemplo?' => str_contains($system, 'Fragmento efetivamente exibido na conversa')
                && str_contains($system, 'opacity: opacidade')
                ? ['opacity é a propriedade e opacidade é a variável que fornece o valor.']
                : ['O trecho usa uma variável substituta chamada valorErradoDaFixture.'],
            str_contains($latest, 'NativeWind') => [$prefix, "```jsx\nclassName=\"flex-col items-center\"\n```"],
            default => [$prefix, 'Examine a direção do contêiner para determinar o eixo.'],
        },
    };
    $answer = implode('', $pieces);
    $record($answer);
    if (!$stream || $latest === 'Simule uma resposta em JSON durante uma pergunta de SQL.') {
        $complete = json_encode([
            'model' => $body['model'],
            'choices' => [['message' => ['content' => $answer], 'finish_reason' => $finishReason]],
            'usage' => $usage,
        ], JSON_THROW_ON_ERROR);
        if (!$stream) return $complete;
        $handle->options[CURLOPT_WRITEFUNCTION]($handle, $complete);
        return true;
    }

    $write = $handle->options[CURLOPT_WRITEFUNCTION];
    foreach ($pieces as $piece) {
        $event = 'data: ' . json_encode(['model' => $body['model'], 'choices' => [['delta' => ['content' => $piece]]]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\r\n\r\n";
        // Exercise SSE framing across callbacks, independently of UTF-8 boundaries.
        $split = strpos($event, 'ç');
        $split = $split === false ? 9 : $split + 1;
        $write($handle, substr($event, 0, $split));
        $write($handle, substr($event, $split));
        usleep(50000);
    }
    if ($aborted) return true;
    if ($latest === 'Simule um evento inválido após a primeira orientação.') {
        $write($handle, "data: {incompleto\r\n\r\n");
        return true;
    }
    $write($handle, 'data: ' . json_encode(['choices' => [['delta' => new stdClass(), 'finish_reason' => $finishReason]]], JSON_THROW_ON_ERROR) . "\r\n\r\n");
    if ($body['stream_options']['include_usage'] ?? false) {
        $write($handle, 'data: ' . json_encode(['model' => $body['model'], 'choices' => [], 'usage' => $usage], JSON_THROW_ON_ERROR) . "\n\n");
    }
    $write($handle, "data: [DONE]\n\n");
    return true;
}
