import 'package:bafo/core/api/api_client.dart';
import 'package:bafo/core/api/pagination.dart';
import 'package:bafo/features/billing/domain/billing_models.dart';

/// Read-only billing (entitlement-only app, SCREENS.md CD6). There is no
/// checkout, trial or coupon call here on purpose: the app never sends a
/// request that could return `purchase_not_available_on_platform`.
/// [planFeatures] is a guest read used only for the feature lines of the
/// organisation's own plan (M58), never to list or sell plans.
abstract interface class BillingRepository {
  /// `GET /billing/subscription` (`billing.view`). Without the permission,
  /// show `me.subscription` instead.
  Future<SubscriptionOverview> subscription();

  /// `GET /plans` → the feature lines of each plan by code (no prices).
  Future<List<PlanFeatures>> planFeatures();

  /// `GET /billing/invoices` (`billing.view`), newest first.
  Future<Paged<InvoiceSummary>> invoices({
    int page = 1,
    int perPage = PageMeta.defaultPerPage,
  });
}

final class ApiBillingRepository implements BillingRepository {
  ApiBillingRepository(this._api);

  final ApiClient _api;

  @override
  Future<SubscriptionOverview> subscription() async =>
      SubscriptionOverview.fromJson(
        (await _api.get('billing/subscription')).dataMap,
      );

  @override
  Future<List<PlanFeatures>> planFeatures() async =>
      (await _api.get('plans')).dataList.map(PlanFeatures.fromJson).toList();

  @override
  Future<Paged<InvoiceSummary>> invoices({
    int page = 1,
    int perPage = PageMeta.defaultPerPage,
  }) async => Paged.fromResponse(
    await _api.get('billing/invoices', query: pageQuery(page, perPage)),
    InvoiceSummary.fromJson,
  );
}
