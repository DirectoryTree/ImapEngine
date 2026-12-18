<?php

namespace DirectoryTree\ImapEngine;

use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\ImapEngine\Collections\FolderCollection;
use DirectoryTree\ImapEngine\Support\FolderPath;

class FolderRepository implements FolderRepositoryInterface
{
    /**
     * The data items to include in the folder LIST request.
     *
     * @var array<string, FolderDataItemInterface>
     */
    protected array $dataItems = [];

    /**
     * Constructor.
     */
    public function __construct(
        protected Mailbox $mailbox
    ) {}

    /**
     * {@inheritDoc}
     */
    public function with(FolderDataItemInterface ...$items): static
    {
        foreach ($items as $item) {
            $this->dataItems[$item->key()] = $item;
        }

        return $this;
    }

    /**
     * {@inheritDoc}
     */
    public function find(string $path): ?FolderInterface
    {
        return $this->get($path)->first();
    }

    /**
     * {@inheritDoc}
     */
    public function findOrFail(string $path): FolderInterface
    {
        return $this->get($path)->firstOrFail();
    }

    /**
     * {@inheritDoc}
     */
    public function create(string $path): FolderInterface
    {
        $this->mailbox->connection()->create(
            FolderPath::encode($this->mailbox, $path)
        );

        return $this->find($path);
    }

    /**
     * {@inheritDoc}
     */
    public function firstOrCreate(string $path): FolderInterface
    {
        return $this->find($path) ?? $this->create($path);
    }

    /**
     * {@inheritDoc}
     */
    public function get(?string $match = '*', ?string $reference = ''): FolderCollection
    {
        $return = array_map(function (FolderDataItemInterface $item) {
            $this->mailbox->capabilities()->require($item->capability());

            return $item->toImap();
        }, $this->dataItems);

        $responses = $this->mailbox->connection()->list(
            FolderPath::encode($this->mailbox, $reference ?? ''),
            FolderPath::encode($this->mailbox, $match ?? '*'),
            return: $return,
        );

        return collect($responses->untagged('LIST'))->map(
            fn (UntaggedResponse $response): Folder => new Folder(
                mailbox: $this->mailbox,
                path: FolderPath::decode($this->mailbox, $response->tokenAt(4)->value),
                attributes: $response->tokenAt(2)->values(),
                delimiter: $response->tokenAt(3)->value,
            )
        )->pipeInto(FolderCollection::class);
    }
}
