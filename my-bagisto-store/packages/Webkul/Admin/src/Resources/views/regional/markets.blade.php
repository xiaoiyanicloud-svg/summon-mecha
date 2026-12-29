@php($first = $listing['items'][0] ?? null)
<div class="tools">
    <h1>@lang('admin::regional.markets')</h1>
    <form class="tools" data-filter>
        <label>
            @lang('admin::regional.enabled')
            <select name="enabled">
                @foreach (['all', 'on', 'off'] as $key)
                    <option value="{{ $key }}">@lang('admin::regional.'.$key)</option>
                @endforeach
            </select>
        </label>
        <button type="submit" class="primary-button" style="color:white">@lang('admin::regional.filter')</button>
    </form>
</div>
<p>
    @if ($first)
        <b>{{ $market }}</b> · {{ $first['currency'] }} · {{ $first['timezone'] }}<br>
    @endif
    @lang('admin::regional.notice')
</p>
<div style="overflow:auto" tabindex="0" role="region" aria-label="@lang('admin::regional.markets')">
    <table>
        <thead>
            <tr>
                @foreach ($columns as $column)
                    <th scope="col">{{ $column->getLabel() }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach ($listing['items'] as $row)
                @continue($row['enabled'] === null)
                <tr data-setting="{{ $row['enabled'] ? 'on' : 'off' }}"
                    data-policy-key="{{ implode('/', [$row['code'], $row['area_key'], $row['flow'], $row['feature']]) }}">
                    <td>{{ $row['area_key'] === '*' ? trans('admin::regional.wide') : $row['area_key'] }}</td>
                    <td>{{ strtoupper($row['entry']) }}</td>
                    @foreach (['flow', 'feature'] as $field)
                        @php($label = 'admin::regional.'.$row[$field])
                        <td>{{ Lang::has($label) ? trans($label) : $row[$field] }}</td>
                    @endforeach
                    <td><span class="badge {{ $row['enabled'] ? 'enabled' : '' }}">
                        {{ trans('admin::regional.'.($row['enabled'] ? 'on' : 'off')) }}
                    </span></td>
                    <td data-policy-version>{{ $row['row_version'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    <p data-empty hidden>@lang('admin::regional.empty')</p>
</div>
<div class="tools">
    @foreach (['prev' => $page - 1, 'next' => $listing['next_page']] as $label => $targetPage)
        @if ($targetPage)
            <a href="{{ route('admin.regional.home', ['market' => $market, 'lang' => $lang, 'page' => $targetPage]) }}">
                @lang('admin::regional.'.$label)
            </a>
        @endif
    @endforeach
</div>
