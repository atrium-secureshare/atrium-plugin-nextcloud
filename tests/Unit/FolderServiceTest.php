<?php

declare(strict_types=1);

namespace OCA\AtriumSecureShare\Tests\Unit;

use OCA\AtriumSecureShare\Db\AtriumShare;
use OCA\AtriumSecureShare\Db\AtriumUpload;
use OCA\AtriumSecureShare\Db\AtriumUploadMapper;
use OCA\AtriumSecureShare\Service\FileResolver;
use OCA\AtriumSecureShare\Service\FolderService;
use OCA\AtriumSecureShare\Tests\MocksNodes;
use OCA\AtriumSecureShare\Tests\ShareFactory;
use OCP\Files\Cache\ICache;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\Storage\IStorage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

// fileNode() and folderNode() build mocks because some tests set expectations
// on them; the others only use them to stub a node tree.
#[AllowMockObjectsWithoutExpectations]
final class FolderServiceTest extends TestCase {
	use MocksNodes;

	public function testReadAllListsEveryChildAndPrefersOriginalName(): void {
		// Owner's own file (no upload record) + one uploaded file whose physical
		// name was suffixed on collision; the recipient must see the original name.
		$ownerFile = $this->fileNode(1, 'owner.txt');
		$uploaded = $this->fileNode(2, 'report_1.pdf');
		$folder = $this->folderNode(10, [$ownerFile, $uploaded]);

		$uploads = $this->createMock(AtriumUploadMapper::class);
		$uploads->expects(self::once())->method('findByFileIds')->with([1, 2])->willReturn([
			$this->upload(2, 'carol@example.com', 'report.pdf'),
		]);

		$service = new FolderService($this->resolverReturning($folder), $uploads, new NullLogger());
		$result = $service->browse($this->share(AtriumShare::MODE_WRITE_ALL, 'bob@example.com'));

		self::assertFalse($result['is_file']);
		$entries = $result['entries'];
		self::assertCount(2, $entries);
		self::assertSame('owner.txt', $entries[0]['name']);
		self::assertSame('report.pdf', $entries[1]['name']); // original, not report_1.pdf
		self::assertFalse($entries[1]['is_own']); // uploaded by carol, listed for bob
	}

	public function testWriteOwnListsOnlyRecipientUploads(): void {
		$mine = $this->fileNode(1, 'mine.pdf');
		$others = $this->fileNode(2, 'others.pdf');
		$ownerFile = $this->fileNode(3, 'owner.txt');
		$folder = $this->folderNode(10, [$mine, $others, $ownerFile]);

		$uploads = $this->createStub(AtriumUploadMapper::class);
		$uploads->method('findByFileIds')->willReturn([
			$this->upload(1, 'bob@example.com', 'mine.pdf'),
			$this->upload(2, 'carol@example.com', 'others.pdf'),
		]);

		$service = new FolderService($this->resolverReturning($folder), $uploads, new NullLogger());
		$result = $service->browse($this->share(AtriumShare::MODE_WRITE_OWN, 'bob@example.com'));

		$entries = $result['entries'];
		self::assertCount(1, $entries);
		self::assertSame('mine.pdf', $entries[0]['name']);
		self::assertTrue($entries[0]['is_own']);
	}

	public function testDropzoneListsNothing(): void {
		$uploads = $this->createMock(AtriumUploadMapper::class);
		$uploads->expects(self::never())->method('findByFileIds');
		// Resolver must never even be consulted for a dropzone listing.
		$resolver = $this->createMock(FileResolver::class);
		$resolver->expects(self::never())->method('resolve');

		$service = new FolderService($resolver, $uploads, new NullLogger());
		self::assertSame(
			['is_file' => false, 'entries' => []],
			$service->browse($this->share(AtriumShare::MODE_DROPZONE, 'bob@example.com')),
		);
	}

	public function testBrowseListsSubFolderReachedByPath(): void {
		$child = $this->fileNode(2, 'nested.pdf');
		$sub = $this->folderNode(20, [$child]);
		$root = $this->folderNode(10, []);
		$root->expects(self::once())->method('get')->with('docs/sub')->willReturn($sub);
		$root->method('getRelativePath')->willReturn('docs/sub');
		$sub->method('getPath')->willReturn('/alice/files/share/docs/sub');

		$uploads = $this->createStub(AtriumUploadMapper::class);
		$uploads->method('findByFileIds')->willReturn([]);

		$service = new FolderService($this->resolverReturning($root), $uploads, new NullLogger());
		$result = $service->browse($this->share(AtriumShare::MODE_READ_ONLY, 'bob@example.com'), 'docs/sub');

		self::assertFalse($result['is_file']);
		self::assertCount(1, $result['entries']);
		self::assertSame('nested.pdf', $result['entries'][0]['name']);
	}

	public function testBrowseReturnsFileEntryForFilePath(): void {
		$file = $this->fileNode(7, 'deep.pdf');
		$file->method('getPath')->willReturn('/alice/files/share/docs/deep.pdf');
		$root = $this->folderNode(10, []);
		$root->expects(self::once())->method('get')->with('docs/deep.pdf')->willReturn($file);
		$root->method('getRelativePath')->willReturn('docs/deep.pdf');

		$uploads = $this->createMock(AtriumUploadMapper::class);
		$uploads->expects(self::once())->method('findByFileIds')->with([7])->willReturn([]);

		$service = new FolderService($this->resolverReturning($root), $uploads, new NullLogger());
		$result = $service->browse($this->share(AtriumShare::MODE_READ_ONLY, 'bob@example.com'), 'docs/deep.pdf');

		self::assertTrue($result['is_file']);
		self::assertSame('deep.pdf', $result['entry']['name']);
		self::assertSame('7', $result['entry']['id']);
	}

	public function testBrowseRejectsTraversalPath(): void {
		$root = $this->folderNode(10, []);
		// A `..` segment must be refused before ever touching the filesystem.
		$root->expects(self::never())->method('get');

		$service = new FolderService($this->resolverReturning($root), $this->createStub(AtriumUploadMapper::class), new NullLogger());
		self::assertNull($service->browse($this->share(AtriumShare::MODE_READ_ONLY, 'bob@example.com'), '../secrets'));
	}

	public function testBrowseRejectsNodeThatEscapesRoot(): void {
		// Even if the backend resolved a node, a path outside the root (null
		// relative path) is refused as defence in depth.
		$stray = $this->fileNode(9, 'stray.pdf');
		$stray->method('getPath')->willReturn('/alice/files/other/stray.pdf');
		$root = $this->folderNode(10, []);
		$root->expects(self::once())->method('get')->with('x')->willReturn($stray);
		$root->method('getRelativePath')->willReturn(null);

		$service = new FolderService($this->resolverReturning($root), $this->createStub(AtriumUploadMapper::class), new NullLogger());
		self::assertNull($service->browse($this->share(AtriumShare::MODE_READ_ONLY, 'bob@example.com'), 'x'));
	}

	public function testBrowseReturnsNullWhenPathMissing(): void {
		$root = $this->folderNode(10, []);
		$root->method('get')->willThrowException(new NotFoundException('gone'));

		$service = new FolderService($this->resolverReturning($root), $this->createStub(AtriumUploadMapper::class), new NullLogger());
		self::assertNull($service->browse($this->share(AtriumShare::MODE_READ_ONLY, 'bob@example.com'), 'missing'));
	}

	public function testResolveChildRejectsForeignUploadInWriteOwn(): void {
		$child = $this->fileNode(2, 'others.pdf');
		$child->method('getPath')->willReturn('/alice/files/share/others.pdf');
		$folder = $this->folderNode(10, []);
		$folder->expects(self::once())->method('getById')->with(2)->willReturn([$child]);
		$folder->method('getRelativePath')->willReturn('others.pdf');

		$uploads = $this->createMock(AtriumUploadMapper::class);
		$uploads->expects(self::once())->method('findByFileIds')->with([2])->willReturn([
			$this->upload(2, 'carol@example.com', 'others.pdf'),
		]);

		$service = new FolderService($this->resolverReturning($folder), $uploads, new NullLogger());
		self::assertNull($service->resolveChild($this->share(AtriumShare::MODE_WRITE_OWN, 'bob@example.com'), 2));
	}

	public function testResolveChildRejectsNodeOutsideFolder(): void {
		$stray = $this->fileNode(9, 'stray.pdf');
		$stray->method('getPath')->willReturn('/alice/files/other/stray.pdf');
		$folder = $this->folderNode(10, []);
		$folder->expects(self::once())->method('getById')->with(9)->willReturn([$stray]);
		// A node outside the share root has no relative path to it.
		$folder->method('getRelativePath')->willReturn(null);

		$service = new FolderService($this->resolverReturning($folder), $this->createStub(AtriumUploadMapper::class), new NullLogger());
		self::assertNull($service->resolveChild($this->share(AtriumShare::MODE_WRITE_ALL, 'bob@example.com'), 9));
	}

	public function testResolveChildAcceptsNestedDescendant(): void {
		// A file deep inside a sub-folder is downloadable in a read-all share.
		$nested = $this->fileNode(3, 'nested.pdf');
		$nested->method('getPath')->willReturn('/alice/files/share/docs/nested.pdf');
		$folder = $this->folderNode(10, []);
		$folder->expects(self::once())->method('getById')->with(3)->willReturn([$nested]);
		$folder->method('getRelativePath')->willReturn('docs/nested.pdf');

		$service = new FolderService($this->resolverReturning($folder), $this->createStub(AtriumUploadMapper::class), new NullLogger());
		self::assertSame($nested, $service->resolveChild($this->share(AtriumShare::MODE_READ_ONLY, 'bob@example.com'), 3));
	}

	public function testUploadRejectedWhenModeIsReadOnly(): void {
		$service = new FolderService($this->createStub(FileResolver::class), $this->createStub(AtriumUploadMapper::class), new NullLogger());
		$this->expectException(NotPermittedException::class);
		$service->handleUpload($this->share(AtriumShare::MODE_READ_ONLY, 'bob@example.com'), 'bob@example.com', $this->emptyStream(), 'x.pdf');
	}

	public function testUploadCreatesCollisionFreeFileAndRecords(): void {
		$folder = $this->folderNode(10, []);
		// report.pdf is taken, report_1.pdf is free.
		$folder->method('nodeExists')->willReturnMap([['report.pdf', true], ['report_1.pdf', false]]);
		$created = $this->fileNode(5, 'report_1.pdf');
		// The stream must reach the cache-consistent newFile(path, content) API,
		// not a separate raw write that leaves oc_filecache at size 0.
		$folder->expects(self::once())->method('newFile')->with('report_1.pdf', self::isStream())->willReturn($created);

		$uploads = $this->newUploadMapper();

		$service = new FolderService($this->resolverReturning($folder), $uploads, new NullLogger());
		$result = $service->handleUpload($this->share(AtriumShare::MODE_WRITE_ALL, 'bob@example.com', 7), 'bob@example.com', $this->emptyStream(), 'report.pdf');
		self::assertSame($created, $result);
	}

	public function testUploadPropagatesContentSizeToCache(): void {
		// The 0-byte bug was newFile()+raw fopen('w'), which
		// wrote the disk but left oc_filecache at size 0. The upload body must reach
		// newFile(path, content) so Nextcloud propagates the size — the created node
		// then reports the real content length, not 0.
		$content = 'Hello, this is upload content of a known size.';
		$stream = fopen('php://memory', 'r+');
		fwrite($stream, $content);
		rewind($stream);

		$folder = $this->folderNode(10, []);
		$folder->method('nodeExists')->willReturn(false);
		$created = $this->createStub(File::class);
		$created->method('getId')->willReturn(5);
		$created->method('getName')->willReturn('report.pdf');
		$created->method('getSize')->willReturn(strlen($content));
		$folder->expects(self::once())
			->method('newFile')
			->with('report.pdf', self::isStream())
			->willReturn($created);

		$uploads = $this->newUploadMapper();

		$service = new FolderService($this->resolverReturning($folder), $uploads, new NullLogger());
		$result = $service->handleUpload($this->share(AtriumShare::MODE_WRITE_ALL, 'bob@example.com', 7), 'bob@example.com', $stream, 'report.pdf');

		self::assertSame(strlen($content), $result->getSize());
	}

	public function testUploadOverwritesRecipientOwnFileInsteadOfDuplicating(): void {
		$folder = $this->folderNode(10, []);
		$existingNode = $this->fileNode(5, 'report.pdf', $folder);
		// An overwrite must go through putContent (cache-consistent), never a raw
		// stream write that would leave the cached size stale.
		$existingNode->expects(self::once())->method('putContent')->with(self::isStream());
		$folder->expects(self::once())->method('getById')->with(5)->willReturn([$existingNode]);
		$folder->expects(self::never())->method('newFile');

		$record = $this->upload(5, 'bob@example.com', 'report.pdf');
		$uploads = $this->createMock(AtriumUploadMapper::class);
		$uploads->expects(self::once())->method('findOwnUploads')->with(7, 'bob@example.com', 'report.pdf')->willReturn([$record]);
		$uploads->expects(self::once())->method('update')->with($record);
		$uploads->expects(self::never())->method('insert');

		$service = new FolderService($this->resolverReturning($folder), $uploads, new NullLogger());
		$result = $service->handleUpload($this->share(AtriumShare::MODE_WRITE_OWN, 'bob@example.com', 7), 'bob@example.com', $this->emptyStream(), 'report.pdf');
		self::assertSame($existingNode, $result);
		self::assertSame(5, $record->getFileId());
	}

	public function testUploadReusesRecordWhoseNodeIsTrashed(): void {
		// The tracked node was deleted into the trash, so it no longer resolves in
		// the share. The upload must create the file and repoint the stale record,
		// leaving exactly one record instead of a second one.
		$folder = $this->folderNode(10, []);
		$folder->method('getById')->willReturn([]);
		$folder->method('nodeExists')->willReturn(false);
		$created = $this->fileNode(6, 'report.pdf', $folder);
		$folder->expects(self::once())->method('newFile')->with('report.pdf', self::isStream())->willReturn($created);

		$stale = $this->upload(5, 'bob@example.com', 'report.pdf');
		$uploads = $this->createMock(AtriumUploadMapper::class);
		$uploads->method('findOwnUploads')->willReturn([$stale]);
		$uploads->expects(self::once())->method('update')->with($stale);
		$uploads->expects(self::never())->method('insert');

		$service = new FolderService($this->resolverReturning($folder), $uploads, new NullLogger());
		$result = $service->handleUpload($this->share(AtriumShare::MODE_WRITE_ALL, 'bob@example.com', 7), 'bob@example.com', $this->emptyStream(), 'report.pdf');
		self::assertSame($created, $result);
		self::assertSame(6, $stale->getFileId());
	}

	public function testUploadToleratesExistingDuplicateRecords(): void {
		// Installations hit by the bug already hold two records for one name, both
		// stale. The upload must succeed, reuse the oldest and add no third record.
		$folder = $this->folderNode(10, []);
		$folder->method('getById')->willReturn([]);
		$folder->method('nodeExists')->willReturn(false);
		$created = $this->fileNode(7, 'report.pdf', $folder);
		$folder->expects(self::once())->method('newFile')->willReturn($created);

		$oldest = $this->upload(5, 'bob@example.com', 'report.pdf');
		$newer = $this->upload(6, 'bob@example.com', 'report.pdf');
		$uploads = $this->createMock(AtriumUploadMapper::class);
		$uploads->method('findOwnUploads')->willReturn([$oldest, $newer]);
		$uploads->expects(self::once())->method('update')->with($oldest);
		$uploads->expects(self::never())->method('insert');

		$service = new FolderService($this->resolverReturning($folder), $uploads, new NullLogger());
		$service->handleUpload($this->share(AtriumShare::MODE_WRITE_ALL, 'bob@example.com', 7), 'bob@example.com', $this->emptyStream(), 'report.pdf');
		self::assertSame(7, $oldest->getFileId());
		self::assertSame(6, $newer->getFileId());
	}

	public function testUploadIntoSubFolderLeavesSameNameInRootAlone(): void {
		$root = $this->folderNode(10, []);
		$sub = $this->subFolderOf($root, 20, 'inbox');
		$inRoot = $this->fileNode(5, 'report.pdf', $root);
		$inRoot->expects(self::never())->method('putContent');
		$root->expects(self::once())->method('getById')->with(5)->willReturn([$inRoot]);
		$sub->method('nodeExists')->willReturn(false);
		$created = $this->fileNode(6, 'report.pdf', $sub);
		$sub->expects(self::once())->method('newFile')->with('report.pdf', self::isStream())->willReturn($created);

		$uploads = $this->newUploadMapper([$this->upload(5, 'bob@example.com', 'report.pdf')]);

		$service = new FolderService($this->resolverReturning($root), $uploads, new NullLogger());
		$result = $service->handleUpload($this->share(AtriumShare::MODE_WRITE_ALL, 'bob@example.com', 7), 'bob@example.com', $this->emptyStream(), 'report.pdf', 'inbox');
		self::assertSame($created, $result);
	}

	public function testUploadIntoRootLeavesSameNameInSubFolderAlone(): void {
		// getById searches the whole subtree, so it finds the sub-folder's file
		// from the root too. Only a direct child of the target may be overwritten.
		$root = $this->folderNode(10, []);
		$sub = $this->folderNode(20, []);
		$inSub = $this->fileNode(5, 'report.pdf', $sub);
		$inSub->expects(self::never())->method('putContent');
		$root->expects(self::once())->method('getById')->with(5)->willReturn([$inSub]);
		$root->method('nodeExists')->willReturn(false);
		$created = $this->fileNode(6, 'report.pdf', $root);
		$root->expects(self::once())->method('newFile')->with('report.pdf', self::isStream())->willReturn($created);

		$uploads = $this->newUploadMapper([$this->upload(5, 'bob@example.com', 'report.pdf')]);

		$service = new FolderService($this->resolverReturning($root), $uploads, new NullLogger());
		$result = $service->handleUpload($this->share(AtriumShare::MODE_WRITE_ALL, 'bob@example.com', 7), 'bob@example.com', $this->emptyStream(), 'report.pdf');
		self::assertSame($created, $result);
	}

	public function testUploadIntoSubFolderResolvesTargetByPath(): void {
		$root = $this->folderNode(10, []);
		$sub = $this->subFolderOf($root, 20, 'inbox');
		$sub->method('nodeExists')->willReturn(false);
		$created = $this->fileNode(5, 'note.txt');
		$sub->expects(self::once())->method('newFile')->with('note.txt', self::isStream())->willReturn($created);

		$uploads = $this->newUploadMapper();

		$service = new FolderService($this->resolverReturning($root), $uploads, new NullLogger());
		$result = $service->handleUpload($this->share(AtriumShare::MODE_WRITE_ALL, 'bob@example.com', 7), 'bob@example.com', $this->emptyStream(), 'note.txt', 'inbox');
		self::assertSame($created, $result);
	}

	public function testUploadAppliesClaimedMtimeToNewFile(): void {
		$folder = $this->folderNode(10, []);
		$folder->method('nodeExists')->willReturn(false);
		$created = $this->fileNode(5, 'report.pdf', $folder);
		$created->expects(self::once())->method('touch')->with(1718006400);
		$folder->method('newFile')->willReturn($created);

		$service = new FolderService($this->resolverReturning($folder), $this->newUploadMapper(), new NullLogger());
		$service->handleUpload($this->share(AtriumShare::MODE_WRITE_ALL, 'bob@example.com', 7), 'bob@example.com', $this->emptyStream(), 'report.pdf', '', '1718006400');
	}

	public function testUploadAppliesClaimedMtimeOnOverwrite(): void {
		$folder = $this->folderNode(10, []);
		$existing = $this->fileNode(5, 'report.pdf', $folder);
		$existing->expects(self::once())->method('touch')->with(1718006400);
		$folder->method('getById')->willReturn([$existing]);

		$uploads = $this->createStub(AtriumUploadMapper::class);
		$uploads->method('findOwnUploads')->willReturn([$this->upload(5, 'bob@example.com', 'report.pdf')]);

		$service = new FolderService($this->resolverReturning($folder), $uploads, new NullLogger());
		$result = $service->handleUpload($this->share(AtriumShare::MODE_WRITE_ALL, 'bob@example.com', 7), 'bob@example.com', $this->emptyStream(), 'report.pdf', '', '1718006400');
		self::assertSame($existing, $result);
	}

	/** @return array<string,array{string}> */
	public static function invalidMtimes(): array {
		return [
			'missing' => [''],
			'zero' => ['0'],
			'one day after epoch' => ['86400'],
			'negative' => ['-1'],
			'explicit sign' => ['+1718006400'],
			'hex' => ['0x10'],
			'exponent' => ['1.7e9'],
			'fraction' => ['1718006400.5'],
			'text' => ['abc'],
			'surrounding space' => [' 1718006400'],
			'trailing newline' => ["1718006400\n"],
			'overflow' => ['99999999999999999999'],
			'future' => [(string)(time() + 86400)],
		];
	}

	#[DataProvider('invalidMtimes')]
	public function testUploadIgnoresInvalidMtime(string $mtime): void {
		$folder = $this->folderNode(10, []);
		$folder->method('nodeExists')->willReturn(false);
		$created = $this->fileNode(5, 'report.pdf', $folder);
		$created->expects(self::never())->method('touch');
		$folder->method('newFile')->willReturn($created);

		$service = new FolderService($this->resolverReturning($folder), $this->newUploadMapper(), new NullLogger());
		$result = $service->handleUpload($this->share(AtriumShare::MODE_WRITE_ALL, 'bob@example.com', 7), 'bob@example.com', $this->emptyStream(), 'report.pdf', '', $mtime);
		self::assertSame($created, $result);
	}

	public function testUploadSetsUploadTimeEvenWhenTouchIsNotPermitted(): void {
		// The upload modes need only create permission, so touch() may fail. The
		// stored upload must still succeed, and upload_time must still be set.
		$cache = $this->createMock(ICache::class);
		$cache->expects(self::once())->method('update')->with(5, self::callback(
			static fn(array $data): bool => array_keys($data) === ['upload_time'] && abs($data['upload_time'] - time()) <= 5,
		));
		$storage = $this->createStub(IStorage::class);
		$storage->method('getCache')->willReturn($cache);

		$folder = $this->folderNode(10, []);
		$folder->method('nodeExists')->willReturn(false);
		$created = $this->fileNode(5, 'report.pdf', $folder);
		$created->method('getStorage')->willReturn($storage);
		$created->expects(self::once())->method('touch')->willThrowException(new NotPermittedException('no update permission'));
		$folder->method('newFile')->willReturn($created);

		$service = new FolderService($this->resolverReturning($folder), $this->newUploadMapper(), new NullLogger());
		$result = $service->handleUpload($this->share(AtriumShare::MODE_WRITE_ALL, 'bob@example.com', 7), 'bob@example.com', $this->emptyStream(), 'report.pdf', '', '1718006400');
		self::assertSame($created, $result);
	}

	public function testUploadSucceedsWhenUploadTimeCannotBeRecorded(): void {
		$folder = $this->folderNode(10, []);
		$folder->method('nodeExists')->willReturn(false);
		$created = $this->fileNode(5, 'report.pdf', $folder);
		$created->method('getStorage')->willThrowException(new NotFoundException('storage gone'));
		$folder->method('newFile')->willReturn($created);

		$service = new FolderService($this->resolverReturning($folder), $this->newUploadMapper(), new NullLogger());
		self::assertSame($created, $service->handleUpload($this->share(AtriumShare::MODE_WRITE_ALL, 'bob@example.com', 7), 'bob@example.com', $this->emptyStream(), 'report.pdf'));
	}

	public function testUploadRejectsTraversalPath(): void {
		$root = $this->folderNode(10, []);
		$root->expects(self::never())->method('get');

		$service = new FolderService($this->resolverReturning($root), $this->createStub(AtriumUploadMapper::class), new NullLogger());
		$this->expectException(NotFoundException::class);
		$service->handleUpload($this->share(AtriumShare::MODE_WRITE_ALL, 'bob@example.com', 7), 'bob@example.com', $this->emptyStream(), 'note.txt', '../escape');
	}

	private function share(int $mode, string $recipient, int $id = 1): AtriumShare {
		return ShareFactory::make(['id' => $id, 'fileId' => 10, 'recipientEmail' => $recipient, 'permissions' => $mode]);
	}

	private function upload(int $fileId, string $uploader, string $originalName): AtriumUpload {
		$upload = new AtriumUpload();
		$upload->setShareId(1);
		$upload->setFileId($fileId);
		$upload->setUploaderEmail($uploader);
		$upload->setOriginalName($originalName);
		$upload->setUploadedAt(new \DateTime());
		return $upload;
	}

	private function fileNode(int $id, string $name, ?Folder $parent = null): File {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn($id);
		if ($parent !== null) {
			$file->method('getParent')->willReturn($parent);
		}
		$file->method('getName')->willReturn($name);
		$file->method('getSize')->willReturn(123);
		$file->method('getMimeType')->willReturn('application/octet-stream');
		return $file;
	}

	/**
	 * @param \OCP\Files\Node[] $children
	 */
	private function folderNode(int $id, array $children): Folder {
		$folder = $this->createMock(Folder::class);
		$folder->method('getId')->willReturn($id);
		$folder->method('getDirectoryListing')->willReturn($children);
		return $folder;
	}

	/**
	 * subFolderOf builds a sub-folder that $root resolves for the upload path
	 * $path (the get + containment check of resolveWithin).
	 */
	private function subFolderOf(Folder $root, int $id, string $path): Folder {
		$sub = $this->folderNode($id, []);
		$sub->method('getPath')->willReturn('/alice/files/share/' . $path);
		$root->expects(self::once())->method('get')->with($path)->willReturn($sub);
		$root->method('getRelativePath')->willReturn('/' . $path);
		return $sub;
	}

	/**
	 * newUploadMapper is a store whose existing own records ($records) all live
	 * elsewhere, so the upload inserts exactly one new record.
	 *
	 * @param AtriumUpload[] $records
	 */
	private function newUploadMapper(array $records = []): AtriumUploadMapper {
		$uploads = $this->createMock(AtriumUploadMapper::class);
		$uploads->method('findOwnUploads')->willReturn($records);
		$uploads->expects(self::never())->method('update');
		$uploads->expects(self::once())->method('insert')->with(self::isInstanceOf(AtriumUpload::class));
		return $uploads;
	}

	/** @return resource */
	private function emptyStream() {
		return fopen('php://memory', 'r');
	}

	private static function isStream(): \PHPUnit\Framework\Constraint\Callback {
		return self::callback(static fn($arg): bool => is_resource($arg) && get_resource_type($arg) === 'stream');
	}
}
