<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class BookImages
{
    /** @return list<string> */
    public static function paths(?object $book): array
    {
        if (! $book) {
            return [];
        }

        return $book->condition_paths !== null ? json_decode($book->condition_paths, true, flags: JSON_THROW_ON_ERROR) : array_filter([$book->condition_path]);
    }

    /** @return array<string, string> */
    public static function rules(): array
    {
        return [
            'condition_photos' => 'nullable|array|max:10',
            'condition_photos.*' => 'required|image|mimes:jpg,jpeg,png,webp|max:5120',
            'condition_photo' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:5120',
            'remove_condition_photos' => 'nullable|array|max:10',
            'remove_condition_photos.*' => 'required|string|regex:/^[a-f0-9]{64}$/|distinct',
        ];
    }

    /**
     * @param  list<string>  $storedPaths
     * @return array{condition_paths: string, condition_path: ?string}
     */
    public static function changes(Request $request, ?object $book, array &$storedPaths): array
    {
        $paths = self::paths($book);
        $remove = $request->input('remove_condition_photos') ?? [];
        $ids = array_map(fn (string $path): string => hash('sha256', $path), $paths);
        if (array_diff($remove, $ids)) {
            throw ValidationException::withMessages(['condition_photos' => 'Ảnh đã thay đổi. Tải lại hồ sơ trước khi sửa.']);
        }
        $paths = array_values(array_filter($paths, fn (string $path): bool => ! in_array(hash('sha256', $path), $remove, true)));
        $files = $request->file('condition_photos', []);
        if ($request->hasFile('condition_photo')) {
            $files[] = $request->file('condition_photo');
        }
        if (count($paths) + count($files) > 10) {
            throw ValidationException::withMessages(['condition_photos' => 'Tối đa 10 ảnh tình trạng cho mỗi cuốn sách.']);
        }
        foreach ($files as $file) {
            $path = $file->store('books');
            if (! $path) {
                throw new RuntimeException('Không lưu được ảnh. Vui lòng thử lại.');
            }
            $storedPaths[] = $paths[] = $path;
        }

        return ['condition_paths' => json_encode($paths, JSON_THROW_ON_ERROR), 'condition_path' => $paths[0] ?? null];
    }

    public static function path(object $book, ?string $photo): ?string
    {
        foreach (self::paths($book) as $path) {
            if ($photo === null || hash_equals(hash('sha256', $path), $photo)) {
                return $path;
            }
        }

        return null;
    }
}
