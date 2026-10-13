import 'package:bafo/core/api/api_exception.dart';
import 'package:bafo/core/models/me.dart';
import 'package:bafo/core/session/session_cubit.dart';
import 'package:bafo/features/billing/data/billing_repository.dart';
import 'package:equatable/equatable.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter_bloc/flutter_bloc.dart';

/// What M58 shows: plan, source, status, dates and seats. Never a price.
final class PlanStatus extends Equatable {
  const PlanStatus({
    this.plan,
    this.source,
    this.status,
    this.endsAt,
    this.daysLeft,
    this.totalDays,
    this.seatsUsed = 0,
    this.seatsTotal = 0,
    this.upcomingPlan,
    this.upcomingStartsAt,
    this.features = const [],
  });

  /// Null: no current subscription.
  final PlanRef? plan;
  final SubscriptionSource? source;
  final SubscriptionStatus? status;
  final DateTime? endsAt;
  final int? daysLeft;
  final int? totalDays;
  final int seatsUsed;
  final int seatsTotal;
  final PlanRef? upcomingPlan;
  final DateTime? upcomingStartsAt;

  /// The plan's feature lines (FEEDBACK_R1.md §11.1), server-localised;
  /// empty when unknown (the screen then lists BAFO's platform features).
  final List<String> features;

  bool get hasPlan => plan != null;

  PlanStatus withFeatures(List<String> features) => PlanStatus(
    plan: plan,
    source: source,
    status: status,
    endsAt: endsAt,
    daysLeft: daysLeft,
    totalDays: totalDays,
    seatsUsed: seatsUsed,
    seatsTotal: seatsTotal,
    upcomingPlan: upcomingPlan,
    upcomingStartsAt: upcomingStartsAt,
    features: features,
  );

  @override
  List<Object?> get props => [
    plan,
    source,
    status,
    endsAt,
    daysLeft,
    totalDays,
    seatsUsed,
    seatsTotal,
    upcomingPlan,
    upcomingStartsAt,
    features,
  ];
}

sealed class SubscriptionStatusState extends Equatable {
  const SubscriptionStatusState();

  @override
  List<Object?> get props => [];
}

final class SubscriptionStatusLoading extends SubscriptionStatusState {
  const SubscriptionStatusLoading();
}

final class SubscriptionStatusLoaded extends SubscriptionStatusState {
  const SubscriptionStatusLoaded(this.status);

  final PlanStatus status;

  @override
  List<Object?> get props => [status];
}

final class SubscriptionStatusFailure extends SubscriptionStatusState {
  const SubscriptionStatusFailure(this.error);

  final ApiException error;

  @override
  List<Object?> get props => [error];
}

/// M58 (entitlement only, SCREENS.md §3.2): `GET /billing/subscription`
/// with `billing.view`, otherwise `me.subscription`.
class SubscriptionStatusCubit extends Cubit<SubscriptionStatusState> {
  SubscriptionStatusCubit({required this._billing, required this._session})
    : super(const SubscriptionStatusLoading());

  final BillingRepository _billing;
  final SessionCubit _session;

  Future<void> load() async {
    emit(const SubscriptionStatusLoading());
    final me = _session.state.me;
    if (me == null || !me.can(Permissions.billingView)) {
      final status = _fromMe(me);
      emit(SubscriptionStatusLoaded(status));
      await _addFeatures(status);
      return;
    }
    try {
      final overview = await _billing.subscription();
      final current = overview.current;
      final upcoming = overview.upcoming;
      final status = PlanStatus(
        plan: current?.plan,
        source: current?.source,
        status: current?.status,
        endsAt: current?.endsAt,
        daysLeft: current?.daysLeft,
        totalDays: current?.totalDays,
        seatsUsed: overview.seatsUsed,
        seatsTotal: overview.seatsTotal,
        upcomingPlan: upcoming?.plan,
        upcomingStartsAt: upcoming?.startsAt,
      );
      emit(SubscriptionStatusLoaded(status));
      await _addFeatures(status);
    } on ApiException catch (error) {
      emit(SubscriptionStatusFailure(error));
    }
  }

  /// The feature lines of the current plan (`GET /plans`), best effort:
  /// the plan card stays as it is when the read fails.
  Future<void> _addFeatures(PlanStatus status) async {
    final code = status.plan?.code;
    if (code == null) return;
    try {
      final plans = await _billing.planFeatures();
      final features = plans
          .where((plan) => plan.code == code)
          .map((plan) => plan.features)
          .firstOrNull;
      if (isClosed || features == null || features.isEmpty) return;
      final current = state;
      if (current is SubscriptionStatusLoaded && current.status == status) {
        emit(SubscriptionStatusLoaded(status.withFeatures(features)));
      }
    } on Object catch (error) {
      debugPrint('Plan features unavailable: $error');
    }
  }

  static PlanStatus _fromMe(Me? me) {
    final subscription = me?.subscription;
    return PlanStatus(
      plan: subscription?.plan,
      source: subscription?.source,
      status: subscription?.status,
      endsAt: subscription?.endsAt,
      daysLeft: subscription?.daysLeft,
      totalDays: subscription?.totalDays,
      seatsUsed: me?.entitlements.seatsUsed ?? 0,
      seatsTotal: me?.entitlements.seatsTotal ?? 0,
    );
  }
}
