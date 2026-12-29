@php
    $supplyResponse = app(\Webkul\Shop\Services\Scenes\SceneSupplyResponse::class)->current($record);
@endphp
<details class="my-4 rounded border p-3">
    <summary>本版承接 · {{ ['accepted'=>'已回执','declined'=>'拒绝','pending'=>'待确认'][$supplyResponse['decision'] ?? 'pending'] }}</summary>
    <p>{{ $supplyResponse['candidate'] ?? '尚无候选方' }} {{ $supplyResponse['reason'] ?? '' }} {{ $supplyResponse['alternative'] ?? '' }}</p>
    @if (!empty($supplyResponse['missing']))<p>待核实字段 {{ implode('、', $supplyResponse['missing']) }}</p>@endif
    <p>先分派，再按实际回执登记。下次保存会替代本版选择，撤销未转单报价并释放临时预留，历史保留在内部记录。</p>
    <form method="POST" action="{{ route('admin.catalog.scene-workflow.request',['id'=>$record->id,'action'=>'supply']) }}" class="grid gap-3 md:grid-cols-2">
        @csrf
        <input type="hidden" name="row_version" value="{{ $record->row_version }}">
        <label>候选方 <select name="role"><option value="merchant">商家</option><option value="developer">受邀开发者</option></select></label>
        <input name="candidate" placeholder="候选方名称 / 业务编号" required>
        <label>结论 <select name="decision"><option value="pending">待确认</option><option value="declined">拒绝</option><option value="accepted">承接</option></select></label>
        <label>设备来源 <select name="mode"><option value="rent">租用</option><option value="own">自带</option></select></label>
        <input name="reason" placeholder="承接或拒绝原因" required>
        <input name="alternative" placeholder="替代安排（拒绝时必填，可注明暂无）">
        <input name="basis" placeholder="能力依据 / 回执编号">
        <input type="number" min="0" name="cost_minor" placeholder="成本（分）">
        <label>可用起日 <input type="date" name="available_from"></label>
        <label>可用末日 <input type="date" name="available_until"></label>
        @foreach (\Webkul\Shop\Services\Scenes\SceneSupplyResponse::CHECKS as $mode => $checks)
            <fieldset class="flex flex-col gap-2"><legend>{{ $mode === 'own' ? '自带设备' : '租用设备' }}</legend>
                @foreach ($checks as $key => $label)<input name="{{ $key }}" placeholder="{{ $label }}">@endforeach
            </fieldset>
        @endforeach
        <button class="secondary-button">记录回执并使旧报价失效</button>
    </form>
</details>
