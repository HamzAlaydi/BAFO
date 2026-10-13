import { listVouchers } from '~/services/billing'

/**
 * Whether the coupon / voucher field is offered at checkout (FEEDBACK_R1 §14, D-R1-16): always with the
 * `coupons` flag; otherwise only when the organisation holds an active voucher (from unused covered
 * passes), which core checkouts accept even though campaign coupons stay off. The voucher list is read
 * once per page view (`GET /billing/vouchers`, `billing.view`); a failure keeps the field hidden.
 */
export function useCouponFieldVisible() {
  const features = useFeatures()
  const auth = useAuthStore()
  const hasActiveVoucher = useState<boolean | null>('bafo:has-active-voucher', () => null)

  onMounted(async () => {
    if (features.enabled('coupons') || hasActiveVoucher.value !== null || !auth.can('billing.view')) return
    try {
      hasActiveVoucher.value = (await listVouchers()).some(voucher => voucher.is_active && voucher.balance_minor > 0)
    }
    catch {
      hasActiveVoucher.value = false
    }
  })

  return computed(() => features.enabled('coupons') || hasActiveVoucher.value === true)
}
