<?php

namespace App\Media;

use App\Models\User;
use Illuminate\Http\File;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

final class Originals
{
    public function __construct(private Inspector $inspector) {}

    public function find(User $user, Source $source): ?array
    {
        $items = DB::table('originals')->where('user_id', $user->id)->where('source_key', $source->key())->value('items');

        return $items ? json_decode($items, true, flags: JSON_THROW_ON_ERROR) : null;
    }

    public function register(User $user, Source $source, array $files): void
    {
        if (! $files || count($files) > config('media.max_items')) {
            throw new MediaError('ITEM_LIMIT', 'Check the number of local files.');
        }
        if ($this->find($user, $source)) {
            throw new MediaError('ALREADY_REGISTERED', 'Remove the previous original before replacing it.');
        }
        $dir = 'originals/'.Str::uuid();
        $disk = Storage::disk('local');
        $items = [];
        $size = 0;
        try {
            foreach ($files as $i => $file) {
                $path = realpath($file);
                if (! $path || ! is_file($path) || ! is_readable($path)) {
                    throw new MediaError('INVALID_FILE', 'Supply readable local files.');
                }
                $size += filesize($path);
                if ($size > config('media.max_bytes')) {
                    throw MediaError::tooLarge();
                }
                $info = $this->inspector->inspect($path);
                $target = $dir.'/'.$i.'.'.$info['extension'];
                if (! $disk->putFileAs($dir, new File($path), basename($target))) {
                    throw new MediaError('STORAGE_FAILURE', 'Could not store the original.', 500);
                }
                $items[] = ['type' => $info['type'], 'path' => $target, 'watermark' => 'clean'];
            }
            DB::table('originals')->insert(['user_id' => $user->id, 'source_key' => $source->key(),
                'items' => json_encode($items, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
        } catch (Throwable $e) {
            $disk->deleteDirectory($dir);
            throw $e;
        }
    }

    public function remove(User $user, Source $source): void
    {
        $record = DB::table('originals')->where('user_id', $user->id)->where('source_key', $source->key())->first();
        if (! $record) {
            throw new MediaError('NOT_FOUND', 'No original for this client and link.');
        }
        $items = json_decode($record->items, true, flags: JSON_THROW_ON_ERROR);
        if (! Storage::disk('local')->deleteDirectory(dirname($items[0]['path']))) {
            throw new MediaError('STORAGE_FAILURE', 'Could not remove originals.', 500);
        }
        DB::table('originals')->where('id', $record->id)->delete();
    }
}
