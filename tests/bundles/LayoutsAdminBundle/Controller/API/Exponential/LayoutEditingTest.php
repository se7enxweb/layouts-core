<?php

declare(strict_types=1);

namespace Netgen\Bundle\LayoutsAdminBundle\Tests\Controller\API\Exponential;

use Doctrine\DBAL\Connection;
use Netgen\Bundle\LayoutsAdminBundle\Tests\Controller\API\JsonApiTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function array_keys;
use function json_decode;

/**
 * Edits a layout stored by Exponential in the way in which the administration app does it.
 *
 * @coversNothing
 */
final class LayoutEditingTest extends JsonApiTestCase
{
    private const LAYOUT_URL = '/nglayouts/app/api/layouts/aaaaaaaa-1111-5111-8000-1111111111aa';

    private Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = $this->createExponentialDatabase();
    }

    protected function tearDown(): void
    {
        foreach (array_keys(require __DIR__ . '/../../../../../_fixtures/exponential/data.php') as $tableName) {
            $this->connection->executeStatement('DROP TABLE IF EXISTS ' . $tableName);
        }

        parent::tearDown();
    }

    public function testCreateAndPublishDraft(): void
    {
        $draft = $this->send(Request::METHOD_POST, '/draft?html=false', Response::HTTP_CREATED);
        self::assertSame('aaaaaaaa-1111-5111-8000-1111111111aa', $draft['id']);
        self::assertSame(1, $this->countDrafts());

        $this->send(Request::METHOD_POST, '/publish', Response::HTTP_NO_CONTENT);
        self::assertSame(0, $this->countDrafts());
    }

    public function testDiscardDraft(): void
    {
        $this->send(Request::METHOD_POST, '/draft?html=false', Response::HTTP_CREATED);
        $this->send(Request::METHOD_DELETE, '/draft', Response::HTTP_NO_CONTENT);
        self::assertSame(0, $this->countDrafts());
    }

    public function testRefusedChangeIsExplained(): void
    {
        $this->send(Request::METHOD_DELETE, '', Response::HTTP_UNPROCESSABLE_ENTITY);

        $this->assertException(
            $this->client->getResponse(),
            Response::HTTP_UNPROCESSABLE_ENTITY,
            '/can only be edited in Exponential/',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function send(string $method, string $path, int $statusCode): array
    {
        // The session of the previous request would need a CSRF token
        $this->client->getCookieJar()->clear();
        $this->client->request($method, self::LAYOUT_URL . $path, [], [], [], $this->jsonEncode([]));

        $response = $this->client->getResponse();
        self::assertSame($statusCode, $response->getStatusCode(), (string) $response->getContent());

        return (array) json_decode((string) $response->getContent(), true);
    }

    private function countDrafts(): int
    {
        return (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM explayouts_layout WHERE identifier = 'aaaaaaaa1111511180001111111111aa' AND status = 1",
        );
    }
}
