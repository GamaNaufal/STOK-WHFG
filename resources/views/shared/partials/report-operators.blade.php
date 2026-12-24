<select id="{{ $id }}" class="form-select" name="user_id" @if(!($deferred ?? false)) data-search-select @endif>
    <option value="">{{ $placeholder }}</option>
    @foreach($users as $user)
        <option value="{{ $user->id }}" @selected((string) $filters['user_id'] === (string) $user->id)>{{ $user->name }}</option>
    @endforeach
</select>
