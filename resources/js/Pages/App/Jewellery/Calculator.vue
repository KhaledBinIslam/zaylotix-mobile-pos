<script setup>
import { Head } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import HowToHint from '@/Components/HowToHint.vue';
import { convertKarat, label, oldGoldValue, price, toGrams, toPoints } from '@/support/goldWeight';

/**
 * ক্যারেট কনভার্টার — the screen the jeweller already uses on the phone (weight in ভরি/আনা/রতি/পয়েন্ট, from karat to karat),
 * plus two sums done at the same counter: the price of a piece at today's rate, and what a customer's old gold is worth.
 * Pure arithmetic in the browser: nothing here is saved or written to the accounts.
 */
const props = defineProps({ rates: Array });

const tab = ref('karat');
const money = (n) => '৳' + Math.round(Number(n) || 0).toLocaleString('en-IN');
const grams = (points) => toGrams(points).toFixed(3) + ' গ্রাম';
const pts = (points) => `${Math.round(points * 100) / 100} পয়েন্ট`;

const emptyWeight = () => ({ vori: 0, anna: 0, rati: 0, point: 0 });

// ---- karat converter
const karat = reactive({ ...emptyWeight(), current: 21, target: 22 });
const result = ref(null);
const karatError = ref('');
function calculate() {
    karatError.value = '';
    result.value = null;
    const w = toPoints(karat);
    if (!w) { karatError.value = 'বর্তমান স্বর্ণের ওজন লিখুন।'; return; }
    const r = convertKarat(w, karat.current, karat.target);
    if (!r) { karatError.value = 'ক্যারেট ১ থেকে ২৪-এর মধ্যে দিন। খাঁটি সোনা মিশিয়ে ২৪ ক্যারেট পুরো হয় না।'; return; }
    result.value = { ...r, weight: w, current: Number(karat.current), target: Number(karat.target) };
}
function reset() {
    Object.assign(karat, emptyWeight(), { current: 21, target: 22 });
    result.value = null;
    karatError.value = '';
}

// ---- price of a piece / value of old gold, at the saved rate (editable here without changing it)
const first = props.rates.find((r) => r.rate) || props.rates[0];
const piece = reactive({ ...emptyWeight(), grade: first?.key, rate: first?.rate ?? '', making: '', stone: '' });
const old = reactive({ ...emptyWeight(), grade: first?.key, rate: first?.rate ?? '', deduct: 15 });
const pickRate = (form) => { form.rate = props.rates.find((r) => r.key === form.grade)?.rate ?? ''; };
const piecePrice = computed(() => price(toPoints(piece), piece.rate, piece.making, piece.stone));
const oldValue = computed(() => oldGoldValue(toPoints(old), old.rate, old.deduct));
const weightFields = [['vori', 'ভরি'], ['anna', 'আনা'], ['rati', 'রতি'], ['point', 'পয়েন্ট']];
</script>

<template>
    <Head title="ক্যারেট কনভার্টার" />
    <AppLayout active="jewelleryCalc">
        <div class="pgttl" data-test="calculator-page">⚖️ ক্যারেট কনভার্টার</div>
        <div class="pgsub">কত ২৪K পাকা স্বর্ণ যোগ করতে হবে</div>
        <HowToHint text="ওজন আর ক্যারেট লিখে 'হিসাব করুন' চাপুন। দাম আর পুরনো সোনার ট্যাবে আজকের দর নিজে থেকেই বসে। এখানকার কোনো হিসাব খাতায় লেখা হয় না।" />

        <div class="jc-wrap">
            <div class="seg" style="margin-bottom:14px">
                <button :class="{ on: tab === 'karat' }" data-test="tab-karat" @click="tab = 'karat'">ক্যারেট</button>
                <button :class="{ on: tab === 'price' }" data-test="tab-price" @click="tab = 'price'">গয়নার দাম</button>
                <button :class="{ on: tab === 'old' }" data-test="tab-old" @click="tab = 'old'">পুরনো সোনা</button>
            </div>

            <template v-if="tab === 'karat'">
                <form class="card" style="margin-bottom:14px" @submit.prevent="calculate">
                    <b>বর্তমান স্বর্ণের ওজন</b>
                    <div class="jc-weight">
                        <div v-for="[key, text] in weightFields" :key="key" class="field"><label>{{ text }}</label><input v-model="karat[key]" type="number" inputmode="decimal" min="0" step="any" :data-test="'k-' + key" @focus="$event.target.select()"></div>
                    </div>
                    <div class="grid2">
                        <div class="field"><label>বর্তমান ক্যারেট</label><input v-model="karat.current" type="number" inputmode="decimal" min="1" max="24" step="any" data-test="k-current"></div>
                        <div class="field"><label>টার্গেট ক্যারেট</label><input v-model="karat.target" type="number" inputmode="decimal" min="1" max="24" step="any" data-test="k-target"></div>
                    </div>
                    <div v-if="karatError" role="alert" class="jc-error">{{ karatError }}</div>
                    <button type="submit" class="btn" data-test="k-calc">হিসাব করুন</button>
                    <button type="button" class="btn ghost" style="margin-top:8px" data-test="k-reset" @click="reset">রিসেট</button>
                </form>

                <div v-if="result" class="card" data-test="k-result">
                    <b>ফলাফল</b>
                    <div class="jc-answer">
                        <div class="jc-sub">{{ result.kind === 'alloy' ? 'প্রয়োজনীয় খাদ' : 'প্রয়োজনীয় ২৪K পাকা স্বর্ণ' }}</div>
                        <div class="jc-big" data-test="k-add">{{ result.kind === 'same' ? 'কিছুই লাগবে না' : label(result.add) }}</div>
                        <div v-if="result.kind !== 'same'" class="jc-sub">= {{ pts(result.add) }} · {{ grams(result.add) }}</div>
                    </div>
                    <div class="jc-row"><span>বর্তমান ওজন</span><span><b>{{ label(result.weight) }}</b> ({{ grams(result.weight) }})</span></div>
                    <div class="jc-row"><span>বর্তমান ক্যারেট</span><b>{{ result.current }}K</b></div>
                    <div class="jc-row"><span>টার্গেট ক্যারেট</span><b>{{ result.target }}K</b></div>
                    <div class="jc-row"><span>যোগ করার পর মোট ওজন</span><span><b data-test="k-total">{{ label(result.total) }}</b> ({{ grams(result.total) }})</span></div>
                    <div class="jc-row"><span>Final Karat</span><b data-test="k-final">{{ result.finalKarat.toFixed(2) }}K</b></div>
                </div>
            </template>

            <template v-else-if="tab === 'price'">
                <div class="card">
                    <div class="field"><label>ক্যারেট</label><select v-model="piece.grade" data-test="p-grade" @change="pickRate(piece)"><option v-for="r in rates" :key="r.key" :value="r.key">{{ r.label }}</option></select></div>
                    <div class="field"><label>প্রতি ভরির দর (৳)</label><input v-model="piece.rate" type="number" inputmode="numeric" min="0" data-test="p-rate"></div>
                    <div class="jc-weight">
                        <div v-for="[key, text] in weightFields" :key="key" class="field"><label>{{ text }}</label><input v-model="piece[key]" type="number" inputmode="decimal" min="0" step="any" :data-test="'p-' + key" @focus="$event.target.select()"></div>
                    </div>
                    <div class="grid2">
                        <div class="field"><label>মজুরি (৳)</label><input v-model="piece.making" type="number" inputmode="numeric" min="0" data-test="p-making"></div>
                        <div class="field"><label>পাথর (৳)</label><input v-model="piece.stone" type="number" inputmode="numeric" min="0"></div>
                    </div>
                    <div class="jc-answer"><div class="jc-sub">{{ label(toPoints(piece)) }} · {{ grams(toPoints(piece)) }}</div><div class="jc-big" data-test="p-total">{{ money(piecePrice) }}</div></div>
                </div>
            </template>

            <template v-else>
                <div class="card">
                    <div class="field"><label>ক্যারেট</label><select v-model="old.grade" @change="pickRate(old)"><option v-for="r in rates" :key="r.key" :value="r.key">{{ r.label }}</option></select></div>
                    <div class="field"><label>প্রতি ভরির দর (৳)</label><input v-model="old.rate" type="number" inputmode="numeric" min="0" data-test="o-rate"></div>
                    <div class="jc-weight">
                        <div v-for="[key, text] in weightFields" :key="key" class="field"><label>{{ text }}</label><input v-model="old[key]" type="number" inputmode="decimal" min="0" step="any" :data-test="'o-' + key" @focus="$event.target.select()"></div>
                    </div>
                    <div class="field"><label>কাটা যাবে (%)</label><input v-model="old.deduct" type="number" inputmode="decimal" min="0" max="100" data-test="o-deduct"></div>
                    <div class="jc-answer"><div class="jc-sub">পুরনো সোনার দাম · {{ label(toPoints(old)) }}</div><div class="jc-big" data-test="o-total">{{ money(oldValue) }}</div></div>
                </div>
            </template>
        </div>
    </AppLayout>
</template>

<style scoped>
.jc-wrap { max-width: 520px; }
.jc-weight { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 8px; margin-top: 10px; }
.jc-answer { text-align: center; background: var(--greenSoft); border-radius: 14px; padding: 14px; margin: 10px 0; }
.jc-big { font-family: var(--font-display); font-size: 26px; font-weight: 700; color: var(--mint); }
.jc-sub { font-size: 13px; color: var(--mut); }
.jc-row { display: flex; justify-content: space-between; gap: 10px; padding: 8px 0; border-bottom: 1px solid var(--line); font-size: 14px; }
.jc-row:last-child { border-bottom: 0; }
.jc-error { background: var(--roseSoft); color: var(--rose); border-radius: 10px; padding: 10px; margin-bottom: 10px; font-size: 13px; }
</style>
