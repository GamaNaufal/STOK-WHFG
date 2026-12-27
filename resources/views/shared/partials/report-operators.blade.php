<select id="{{ $id }}" class="form-select" name="user_id" @if(!($deferred ?? false)) data-search-select @endif>
    <option value="">{{ $placeholder }}</option>
    @if($id === 'audit-user')
        <option value="system" @selected($filters['user_id'] === 'system')>Sistem / petugas tidak tercatat</option>
    @endif
    @foreach($users as $user)
        <option value="{{ $user->id }}" @selected((string) $filters['user_id'] === (string) $user->id)>{{ $user->name }}</option>
    @endforeach
</select>
