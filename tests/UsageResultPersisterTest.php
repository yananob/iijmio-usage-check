<?php declare(strict_types=1);

namespace Tests;

use App\Services\UsageResultPersister;
use Carbon\Carbon;
use Google\Cloud\Firestore\CollectionReference;
use Google\Cloud\Firestore\DocumentReference;
use Google\Cloud\Firestore\FirestoreClient;
use PHPUnit\Framework\TestCase;

final class UsageResultPersisterTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function testSaveDailyHistoryStoresAndReturnsTokyoTimestamp(): void
    {
        Carbon::setTestNow(Carbon::parse('2025-02-15 15:30:45', 'UTC'));
        $document = $this->createMock(DocumentReference::class);
        $document->expects($this->once())->method('set')->with([
            '2025-02-16' => [
                'user' => 1.5,
                'coupon' => 7.5,
                'updatedAt' => '2025-02-16 00:30:45',
            ],
        ], ['merge' => true])->willReturn([]);
        $collection = $this->createMock(CollectionReference::class);
        $collection->expects($this->once())->method('document')->with('history')->willReturn($document);
        $firestore = $this->createMock(FirestoreClient::class);
        $firestore->expects($this->once())->method('collection')->with('test')->willReturn($collection);

        $persister = new UsageResultPersister($firestore, 'test');
        $this->assertSame('2025-02-16 00:30:45', $persister->saveDailyHistory(['user' => 1.5], 7.5));
    }

    public function testEmptyHistoryDoesNotRecordTimestamp(): void
    {
        $firestore = $this->createMock(FirestoreClient::class);
        $firestore->expects($this->never())->method('collection');
        $persister = new UsageResultPersister($firestore, 'test');

        $this->assertNull($persister->saveDailyHistory([], 0.0));
    }
}
