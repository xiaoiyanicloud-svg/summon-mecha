<x-admin::layouts>
    <x-slot:title>线下收支核对</x-slot>
    <h1 class="text-xl font-bold">线下收支核对</h1>
    <p class="my-3">仅登记已发生的人民币流水和已核实的扣费依据。本页不会发起转账。请按类型填写商城订单、商家订单、商家售后工单或结算单的数字 ID。押金单列。另一名财务人员核对原始回单后方可通过。</p>
    @foreach ($errors->all() as $message)
        <p class="text-red-600">{{ $message }}</p>
    @endforeach
    <form method="post" action="{{ route('admin.sales.orders.record') }}" class="flex flex-wrap gap-3 items-center my-4">
        @csrf
        <select name="kind" class="border p-2">
            @foreach ($labels as $key => $label)
                <option value="{{ $key }}" @selected(old('kind') === $key)>{{ $label }}</option>
            @endforeach
        </select>
        <label>单据 ID <input class="border p-2" name="subject_id" required type="number" min="1" value="{{ old('subject_id', request('subject_id')) }}"></label>
        <label>金额（分）<input class="border p-2" name="amount_cents" required type="number" min="1" value="{{ old('amount_cents') }}"></label>
        <label>银行流水或扣费凭证号 <input class="border p-2" name="payment_ref" required maxlength="120" value="{{ old('payment_ref') }}"></label>
        <label>发生时间 <input class="border p-2" name="occurred_at" required type="datetime-local" value="{{ old('occurred_at') }}"></label>
        <button class="primary-button">提交复核</button>
    </form>
    <details class="my-4">
        <summary>登记已签租赁合同或单品议价审批</summary>
        <form method="post" action="{{ route('admin.sales.orders.contract') }}" class="my-4 flex flex-wrap gap-2">
            @csrf
            <input required class="border p-2" name="line_id" type="number" min="1" placeholder="商家单 ID">
            <input required class="border p-2" name="contract_no" maxlength="64" placeholder="签约凭证号">
            <label>签署时间 <input class="border p-2" required name="signed_at" type="datetime-local"></label>
            <button class="secondary-button">登记签约</button>
        </form>
        <p>同一客户、规格、租售方式、数量及天数仅最新版本生效。单次使用，租赁按天填写，购买按 1 天填写。请将审批编号提供给客户。</p>
        <form method="post" action="{{ route('admin.sales.orders.price') }}" class="my-4 flex flex-wrap gap-2">
            @csrf
            <select name="mode" class="border p-2"><option value="buy">购买</option><option value="rent">租赁</option></select>
            <input required class="border p-2" name="approval_ref" maxlength="80" placeholder="唯一审批编号">
            @foreach (['customer_id'=>'客户 ID','sku_id'=>'商户 SKU ID','qty'=>'数量','days'=>'天数','unit_cents'=>'单价（分）'] as $field => $label)
                <input class="border p-2" type="number" min="1" required name="{{ $field }}" placeholder="{{ $label }}">
            @endforeach
            <label>有效期至 <input class="border p-2" required name="expires_at" type="datetime-local"></label>
            <button class="secondary-button">核准议价</button>
        </form>
    </details>
    <table class="w-full text-left">
        <thead><tr><th>凭证</th><th>业务单据</th><th>金额（分）</th><th>流水号 / 发生时间</th><th>录入 / 复核</th><th>状态</th></tr></thead>
        <tbody>
            @foreach ($records as $record)
                <tr class="border-b">
                    <td>#{{ $record->id }}</td><td>{{ $labels[$record->kind] }} #{{ $record->subject_id }}</td>
                    <td>{{ $record->amount_cents }}</td><td>{{ $record->reference }}<br>{{ $record->occurred_at }}</td>
                    <td>{{ $record->recorded_by }} / {{ $record->reviewed_by ?? '—' }}</td>
                    <td class="py-3">
                        {{ ['exception'=>'取消后到账，待人工核对','pending'=>'待复核','approved'=>'已核销','rejected'=>'已驳回'][$record->state] }}
                        @if ($record->state === 'pending' && $actor !== (int) $record->recorded_by)
                            <form method="post" action="{{ route('admin.sales.orders.review', $record->id) }}">
                                @csrf
                                <button class="secondary-button" name="decision" value="approve">核对通过</button>
                                <button class="secondary-button" name="decision" value="reject">驳回</button>
                            </form>
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
    {{ $records->links() }}
</x-admin::layouts>
