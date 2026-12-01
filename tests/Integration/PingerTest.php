<?php
declare(strict_types=1);

namespace DRESeo\Test\Integration;

use DRESeo\Service\Pinger;
use DRESeo\Service\PingOutcome;
use DRESeo\Test\Integration\Double\RecordingHttpAdapter;
use Laminas\Http\Client;
use PHPUnit\Framework\TestCase;

/**
 * The Pinger reports what IndexNow answered, through Laminas' real HTTP client
 * with its test adapter standing in for the network.
 */
final class PingerTest extends TestCase
{
    private const URLS = ['https://data.africamultiple.uni-bayreuth.de/s/amira/item/1'];

    private RecordingHttpAdapter $adapter;

    private Pinger $pinger;

    protected function setUp(): void
    {
        $this->adapter = new RecordingHttpAdapter();
        $adapter = $this->adapter;
        $this->pinger = new Pinger(static function () use ($adapter): Client {
            $client = new Client();
            $client->setAdapter($adapter);
            return $client;
        });
    }

    /** @param string[] $urls */
    private function submit(string $key = 'a1b2c3d4e5f60718', array $urls = self::URLS): int
    {
        return $this->pinger->submitIndexNow(
            'data.africamultiple.uni-bayreuth.de',
            $key,
            'https://data.africamultiple.uni-bayreuth.de/' . $key . '.txt',
            $urls
        );
    }

    public function testReturnsTheStatusIndexNowAnswered(): void
    {
        $this->adapter->setResponse("HTTP/1.1 202 Accepted\r\n\r\n");
        $this->assertSame(202, $this->submit());
        $this->assertSame(PingOutcome::Accepted, PingOutcome::fromStatus(202));

        $this->adapter->setResponse("HTTP/1.1 403 Forbidden\r\n\r\n");
        $this->assertSame(403, $this->submit());

        $this->adapter->setResponse("HTTP/1.1 503 Service Unavailable\r\n\r\n");
        $this->assertSame(503, $this->submit());
    }

    /** A transport failure reaches the job, which logs why. */
    public function testATransportFailureThrows(): void
    {
        $this->adapter->setNextRequestWillFail(true);
        $this->expectException(\Throwable::class);
        $this->submit();
    }

    /** Each submission has a client of its own: nothing it sets outlives it. */
    public function testEachSubmissionGetsAFreshClient(): void
    {
        $clients = [];
        $pinger = new Pinger(function () use (&$clients): Client {
            $client = new Client();
            $client->setAdapter($this->adapter);
            return $clients[] = $client;
        });
        $this->adapter->setResponse("HTTP/1.1 200 OK\r\n\r\n");

        $pinger->submitIndexNow('example.test', 'a1b2c3d4e5f60718', 'https://example.test/a1b2c3d4e5f60718.txt', self::URLS);
        $pinger->submitIndexNow('example.test', 'a1b2c3d4e5f60718', 'https://example.test/a1b2c3d4e5f60718.txt', self::URLS);

        $this->assertCount(2, $clients);
        $this->assertNotSame($clients[0], $clients[1]);
    }

    /** A key IndexNow could never verify, or nothing to say, is not sent at all. */
    public function testAMalformedKeyOrAnEmptyListIsNeverSent(): void
    {
        $this->adapter->setResponse("HTTP/1.1 200 OK\r\n\r\n");
        $this->assertSame(Pinger::NOT_SENT, $this->submit('not-hex!'));
        $this->assertSame(Pinger::NOT_SENT, $this->submit('abc'));
        $this->assertSame(Pinger::NOT_SENT, $this->submit(urls: ['', '']));
        $this->assertSame([], $this->adapter->bodies, 'nothing reached the network');

        $this->assertSame(200, $this->submit());
    }

    public function testTheSubmissionIsTheJsonIndexNowDocuments(): void
    {
        $this->adapter->setResponse("HTTP/1.1 200 OK\r\n\r\n");
        $this->submit(urls: [self::URLS[0], self::URLS[0], 'https://data.africamultiple.uni-bayreuth.de/s/amira/item/2']);

        $this->assertSame([
            'host' => 'data.africamultiple.uni-bayreuth.de',
            'key' => 'a1b2c3d4e5f60718',
            'keyLocation' => 'https://data.africamultiple.uni-bayreuth.de/a1b2c3d4e5f60718.txt',
            'urlList' => [self::URLS[0], 'https://data.africamultiple.uni-bayreuth.de/s/amira/item/2'],
        ], json_decode($this->adapter->bodies[0], true), 'one entry per URL');
    }
}
