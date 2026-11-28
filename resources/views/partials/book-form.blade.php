@php($book = $book ?? null)
<div class="form-grid">
<label class="full">Tên sách <span class="required">*</span><input name="title" value="{{ old('title', $book?->title) }}" required maxlength="255" placeholder="Ví dụ: Giáo trình Kinh tế vi mô"></label>
<label>Tác giả<input name="author" value="{{ old('author', $book?->author) }}" maxlength="255" placeholder="Chưa rõ có thể để trống"></label>
<label>Nhà xuất bản<input name="publisher" value="{{ old('publisher', $book?->publisher) }}" maxlength="255"></label>
<label>Năm xuất bản<input type="number" name="year" min="1450" max="{{ date('Y')+1 }}" value="{{ old('year', $book?->year) }}"></label>
<label>ISBN<input name="isbn" maxlength="30" value="{{ old('isbn', $book?->isbn) }}"></label>
<label>Tình trạng <span class="required">*</span><select name="condition" required>@foreach(['Tốt','Có ghi chú','Có hư hỏng'] as $condition)<option @selected(old('condition',$book?->condition)===$condition)>{{ $condition }}</option>@endforeach</select></label>
<label>Người đóng góp<select name="contributor_id" data-searchable-select @disabled($book?->applied_at)><option value="">Không gắn sinh viên</option>@foreach($students as $student)<option value="{{ $student->id }}" @selected((string)old('contributor_id',$book?->contributor_id)===(string)$student->id)>{{ $student->name }} · {{ $student->student_code }}</option>@endforeach</select><small>{{ $book?->applied_at ? 'Đã tiếp nhận: giữ nguyên người đóng góp.' : 'Tìm theo tên hoặc MSSV. Để trống nếu không gắn sinh viên.' }}</small></label>
<label class="full">Mô tả tình trạng<textarea name="description" rows="3" maxlength="2000" placeholder="Ghi chú, trang rách hoặc phần cần đối chiếu...">{{ old('description',$book?->description) }}</textarea></label>
<label class="file-field">Ảnh bìa<input type="file" name="cover" accept="image/jpeg,image/png,image/webp"><small>JPG, PNG, WebP · tối đa 5 MB</small></label>
<label class="file-field">Trang xuất bản / bản quyền<input type="file" name="copyright" accept="image/jpeg,image/png,image/webp"><small>Cần đủ hai ảnh trước khi duyệt.</small></label>
<div class="full"><label class="file-field">Ảnh tình trạng sách<input type="file" name="condition_photos[]" multiple accept="image/jpeg,image/png,image/webp" data-image-preview="condition-previews"><small>Tối đa 10 ảnh, mỗi ảnh tối đa 5 MB. Ảnh mới được thêm vào ảnh đang có.</small></label><div id="condition-previews" class="condition-previews"></div>
@if($book)<div class="condition-previews">@foreach(\App\Services\BookImages::paths($book) as $path)<label><img src="{{ route('admin.books.image',['id'=>$book->id,'kind'=>'condition','photo'=>hash('sha256',$path)]) }}" alt="Ảnh tình trạng {{ $loop->iteration }}"><span class="checkbox"><input type="checkbox" name="remove_condition_photos[]" value="{{ hash('sha256',$path) }}">Bỏ ảnh này khi lưu</span></label>@endforeach</div>@endif</div>
</div>
