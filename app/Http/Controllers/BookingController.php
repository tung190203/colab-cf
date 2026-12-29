<?php

namespace App\Http\Controllers;

use App\Events\NewBookingCreated;
use App\Models\Booking;
use App\Models\Table;
use App\Models\FloorLayout;
use App\Models\Package;
use App\Models\Extra;
use App\Models\User;
use App\Models\VipCard;
use App\Notifications\BookingCreated;
use App\Services\MomoService;
use App\Services\StockDeductionService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class BookingController extends Controller
{
    public function store(Request $request, MomoService $momo)
    {
        $validated = $request->validate([
            'package_id' => 'nullable|exists:packages,id,is_active,1',
            'table' => 'nullable|exists:tables,code,is_active,1',
            'start_time' => 'nullable|date',
            'end_time' => 'required|date|after:now',
            'extras' => 'array',
            'extras.*.id' => 'exists:extras,id',
            'extras.*.quantity' => 'integer|min:1',
            'extras.*.free_applied' => 'integer|min:0',
            'payment_method' => 'required|in:momo,card,none,cash,transfer',
            'customer_name' => 'required|string|max:255',
            'customer_phone' => 'required|string|max:15',
            'mode_booking' => 'required|in:seat,room,order',
            'note' => 'nullable|string|max:500',
            'address' => 'nullable|string|max:255',
            'seat_count' => 'nullable|integer|min:1',
            'seat_names' => 'nullable|string|max:255',
        ]);

        $startTime = isset($validated['start_time'])
            ? Carbon::parse($validated['start_time'])
            : now();

        $tableId = null;
        $selectedTable = null;
        if (!empty($validated['table'])) {
            $selectedTable = Table::where('code', $validated['table'])
                ->where('is_active', true)
                ->first();
            if ($selectedTable) {
                $tableId = $selectedTable->id;

                // Kiểm tra trùng lịch
                $conflict = Booking::where('table_id', $tableId)
                    ->where('is_served', 0)
                    ->whereIn('status', ['confirmed', 'pending'])
                    ->where(function ($query) use ($startTime, $validated) {
                        $query->whereBetween('start_time', [$startTime, $validated['end_time']])
                            ->orWhereBetween('end_time', [$startTime, $validated['end_time']])
                            ->orWhere(function ($q) use ($startTime, $validated) {
                                $q->where('start_time', '<=', $startTime)
                                    ->where('end_time', '>=', $validated['end_time']);
                            });
                    })->exists();

                if ($conflict && $validated['mode_booking'] === 'room') {
                    return response()->json(['message' => 'Phòng đã được đặt trong khoảng thời gian này'], 422);
                }
            }
        }

        // Auto fallback for package_id if not provided
        $packageId = $validated['package_id'] ?? null;
        if (!$packageId) {
            $packageId = Package::where('is_active', true)->value('id') ?? 1;
        }

        // Tính tổng tiền
        $package = Package::find($packageId);
        $hasExtras = !empty($validated['extras']);
        $isFloor2 = $selectedTable && ($selectedTable->floor == 2 || in_array($selectedTable->category, ['meeting_room', 'vip_room', 'box_room']));

        // Floor 2 Pricing logic override vs Floor 1 Package pricing
        if ($isFloor2) {
            $start = Carbon::parse($startTime);
            $end = Carbon::parse($validated['end_time']);
            if ($validated['mode_booking'] === 'seat') {
                $seatCount = (int) ($request->input('seat_count') ?? 1);
                $seatPrice = $selectedTable->seat_price ?: 50000;
                $days = max(1, (int) ceil($start->diffInHours($end) / 24));
                $total = $seatPrice * $seatCount * $days;
            } else if ($validated['mode_booking'] === 'room') {
                $blockPrice = $selectedTable->block_price ?: 300000;
                $diffMinutes = max(1, $start->diffInMinutes($end));
                $blocks = (int) ceil($diffMinutes / 180);
                $total = $blockPrice * $blocks;
            } else {
                $total = 0;
            }
        } else {
            $total = $package ? (int) $package->price : 0;
        }

        $serviceQuantities = [];
        $freeDrinksLeft = (!$isFloor2 && $package) ? (int) ($package->free_drinks_count ?? 0) : 0;
        $excludeFreeCategories = ['desserts', 'services', 'office_services', 'other_services'];

        if ($hasExtras) {
            foreach ($validated['extras'] as $srv) {
                $extra = Extra::find($srv['id']);
                if ($extra) {
                    $quantity = (int) $srv['quantity'];
                    $freeApplied = 0;

                    if ($freeDrinksLeft > 0 && !in_array($extra->category, $excludeFreeCategories, true)) {
                        $freeApplied = min($quantity, $freeDrinksLeft);
                        $freeDrinksLeft -= $freeApplied;
                    }

                    $payableQty = max(0, $quantity - $freeApplied);
                    $lineTotal = $payableQty * (int) $extra->price;
                    $total += $lineTotal;

                    $serviceQuantities[$srv['id']] = [
                        'quantity' => $quantity,
                        'free_applied' => $freeApplied,
                    ];
                }
            }
        }

        // Xác định status ban đầu
        $status = 'pending'; // Tất cả đơn ban đầu đều là pending chờ thanh toán/xác nhận

        // Tạo booking
        DB::beginTransaction();
        try {
            $booking = Booking::create([
                'package_id' => $packageId,
                'table_id' => $tableId,
                'start_time' => $startTime,
                'end_time' => Carbon::parse($validated['end_time'])->format('Y-m-d H:i:s'),
                'total_price' => $total,
                'payment_method' => $validated['payment_method'],
                'status' => $status,
                'full_name' => $validated['customer_name'],
                'phone' => $validated['customer_phone'],
                'is_served' => 0,
                'mode_booking' => $validated['mode_booking'],
                'seat_names' => $validated['seat_names'] ?? null,
                'note' => $validated['note'] ?? null,
                'address' => $validated['address'] ?? null,
            ]);

            if (!empty($serviceQuantities)) {
                $booking->extras()->attach($serviceQuantities);
            }

            if ($validated['payment_method'] !== 'momo') {
                $booking->load('package', 'table', 'extras');
                $today = Carbon::today();
                if (Carbon::parse($booking->start_time)->isSameDay($today)) {
                    $user = User::where('role', 'admin')->first();
                    $user->notify(new BookingCreated($booking));
                    broadcast(new NewBookingCreated($booking))->toOthers();
                }
            }

            DB::commit();

            if ($validated['payment_method'] === 'momo') {
                return $this->handleMomoPayment($booking, $package, $total, $momo);
            }

            return response()->json([
                'message' => 'Đặt bàn thành công',
                'booking' => $booking->load('package', 'table', 'extras'),
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error creating booking: ' . $e->getMessage());
            return response()->json(['message' => 'Lỗi hệ thống, vui lòng thử lại sau'], 500);
        }
    }
    private function handleMomoPayment($booking, $package, $total, MomoService $momo)
    {
        $orderId = 'booking_' . $booking->id;
        $orderInfo = "Đặt bàn - " . $package->name;

        $momoResponse = $momo->createPayment($orderId, $total, $orderInfo);

        if (!$momoResponse || !isset($momoResponse['payUrl'])) {
            return response()->json(['error' => 'Lỗi khi tạo thanh toán Momo'], 500);
        }

        return response()->json([
            'payUrl' => $momoResponse['payUrl'],
            'booking_id' => $booking->id
        ]);
    }

    public function handleMomoCallback(Request $request)
    {
        $orderId = $request->input('orderId');
        $bookingId = str_replace('booking_', '', $orderId);

        $booking = Booking::find($bookingId);
        if (!$booking) {
            return response('Booking not found', 404);
        }

        if ($request->input('resultCode') == 0) {
            $booking->status = 'confirmed';
            $booking->load('package', 'table', 'extras');
            $today = Carbon::today();

            if (Carbon::parse($booking->start_time)->isSameDay($today)) {
                $user = User::where('role', 'admin')->first();
                    $user->notify(new BookingCreated($booking));
                broadcast(new NewBookingCreated($booking))->toOthers();
            }
        } else {
            $booking->status = 'cancelled';
        }

        $booking->save();

        return response('OK', 200);
    }

    public function extras()
    {
        $categories = ['services'];
        $extras = Extra::select('id', 'category', 'name', 'price', 'image', 'tags')
            ->whereNotIn('category', $categories)
            ->where('status', true)
            ->get()
            ->groupBy('category')
            ->map(function ($items) {
                return $items->map(function ($item) {
                    return [
                        'id' => $item->id,
                        'name' => $item->name,
                        'price' => $item->price,
                        'image' => $item->image,
                        'tags' => $item->tags
                    ];
                })->values();
            });

        return response()->json($extras);
    }

    public function packages()
    {
        $packages = Package::where('is_active', true)
            ->get()
            ->groupBy('category')
            ->map(function ($items) {
                return $items->map(function ($item) {
                    return [
                        'id' => $item->id,
                        'name' => $item->name,
                        'price' => $item->price,
                        'category' => $item->category,
                        'duration' => $item->duration,
                        'duration_label' => $item->duration_label,
                        'free_drinks_count' => $item->free_drinks_count,
                    ];
                })->values();
            });
        return response()->json($packages);
    }

    public function adminPackages(Request $request)
    {
        $query = Package::query();

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('category', 'like', "%{$search}%");
            });
        }

        return response()->json([
            'items' => $query->withCount('bookings')
                ->orderBy('category')
                ->orderBy('duration')
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function storePackage(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'category' => 'required|string|max:255',
            'price' => 'required|integer|min:0',
            'duration' => 'required|integer|min:1',
            'duration_label' => 'nullable|string|max:255',
            'is_active' => 'boolean',
            'free_drinks_count' => 'nullable|integer|min:0',
        ]);
        $validated['is_active'] = $request->has('is_active') ? $request->boolean('is_active') : true;
        $validated['free_drinks_count'] = (int) ($validated['free_drinks_count'] ?? 0);

        $package = Package::create($validated);

        return response()->json([
            'message' => 'Thêm gói thành công',
            'item' => $package,
        ], 201);
    }

    public function updatePackage(Request $request, Package $package)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'category' => 'required|string|max:255',
            'price' => 'required|integer|min:0',
            'duration' => 'required|integer|min:1',
            'duration_label' => 'nullable|string|max:255',
            'is_active' => 'boolean',
            'free_drinks_count' => 'nullable|integer|min:0',
        ]);
        $validated['is_active'] = $request->has('is_active') ? $request->boolean('is_active') : $package->is_active;
        $validated['free_drinks_count'] = (int) ($validated['free_drinks_count'] ?? 0);

        $package->update($validated);

        return response()->json([
            'message' => 'Cập nhật gói thành công',
            'item' => $package,
        ]);
    }

    public function destroyPackage(Package $package)
    {
        if ($package->bookings()->exists()) {
            return response()->json([
                'message' => 'Không thể xoá gói đã có đơn đặt. Hãy sửa thông tin gói thay vì xoá.',
            ], 422);
        }

        $package->delete();

        return response()->json([
            'message' => 'Xoá gói thành công',
        ]);
    }

    public function tables()
{
    $tables = Table::select('id', 'code', 'category', 'status', 'total_seating')
        ->where('is_active', true)
        ->get()
        ->groupBy('category')
        ->map(function ($items) {
            return $items->map(function ($item) {
                $bookedSeats = $this->activeBookingQuery()
                    ->where('table_id', $item->id)
                    ->whereDate('start_time', today())
                    ->where('mode_booking', 'seat')
                    ->count();
                $hasRoomBooking = $this->activeBookingQuery()
                    ->where('table_id', $item->id)
                    ->whereDate('start_time', today())
                    ->where('mode_booking', 'room')
                    ->exists();
                return [
                    'id' => $item->id,
                    'code' => $item->code,
                    'total_seating' => $item->total_seating,
                    'booked_seats' => $bookedSeats,
                    'has_room_booking' => $hasRoomBooking,
                ];
            })->values();
        });

    return response()->json($tables);
    }

    public function adminTables(Request $request)
    {
        $query = Table::query();

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('code', 'like', "%{$search}%")
                    ->orWhere('category', 'like', "%{$search}%")
                    ->orWhere('status', 'like', "%{$search}%");
            });
        }

        return response()->json([
            'items' => $query->withCount('bookings')
                ->orderBy('category')
                ->orderBy('code')
                ->get(),
        ]);
    }

    public function storeTable(Request $request)
    {
        $validated = $request->validate([
            'code' => 'required|string|max:255|unique:tables,code',
            'category' => 'required|string|max:255',
            'status' => 'required|in:free,occupied',
            'total_seating' => 'required|integer|min:0',
            'is_active' => 'boolean',
        ]);
        $validated['is_active'] = $request->has('is_active') ? $request->boolean('is_active') : true;

        $table = Table::create($validated);

        return response()->json([
            'message' => 'Thêm bàn thành công',
            'item' => $table,
        ], 201);
    }

    public function updateTable(Request $request, Table $table)
    {
        $validated = $request->validate([
            'code' => 'required|string|max:255|unique:tables,code,' . $table->id,
            'category' => 'required|string|max:255',
            'status' => 'required|in:free,occupied',
            'total_seating' => 'required|integer|min:0',
            'is_active' => 'boolean',
        ]);
        $validated['is_active'] = $request->has('is_active') ? $request->boolean('is_active') : $table->is_active;

        $table->update($validated);

        return response()->json([
            'message' => 'Cập nhật bàn thành công',
            'item' => $table,
        ]);
    }

    public function destroyTable(Table $table)
    {
        if ($table->bookings()->exists()) {
            return response()->json([
                'message' => 'Không thể xoá bàn đã có đơn đặt. Hãy sửa trạng thái hoặc mã bàn thay vì xoá.',
            ], 422);
        }

        $table->delete();

        return response()->json([
            'message' => 'Xoá bàn thành công',
        ]);
    }

    public function checkTableAvailability(Request $request)
    {
        $tableId = $request->table_id;
        $startTime = $request->start_time;
        $endTime = $request->end_time;
        $modeBooking = $request->mode_booking;

        // Lấy thông tin của bàn từ table_id
        $table = Table::where('is_active', true)->findOrFail($tableId);

        if ($modeBooking == 'seat') {
            $maxSeats = $table->total_seating;

            if (in_array($table->code, ['C1', 'C2', 'C3'])) {
                $idC1 = Table::where('code', 'C1')->value('id');
                $hasRoomBooking = $this->activeBookingQuery()
                    ->where('table_id', $idC1)
                    ->where('mode_booking', 'room')
                    ->where(function ($query) use ($startTime, $endTime) {
                        $query->whereBetween('start_time', [$startTime, $endTime])
                            ->orWhereBetween('end_time', [$startTime, $endTime])
                            ->orWhere(function ($q) use ($startTime, $endTime) {
                                $q->where('start_time', '<=', $startTime)
                                    ->where('end_time', '>=', $endTime);
                            });
                    })
                    ->exists();

                if ($hasRoomBooking) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Phòng C1 đã được đặt trong thời gian bạn chọn. Vui lòng chọn lại.',
                    ], 409);
                }
            }

            // Kiểm tra số ghế đã được đặt
            $bookedSeats = $this->activeBookingQuery()
                ->where('table_id', $tableId)
                ->where('mode_booking', 'seat')
                ->where(function ($query) use ($startTime, $endTime) {
                    $query->whereBetween('start_time', [$startTime, $endTime])
                        ->orWhereBetween('end_time', [$startTime, $endTime])
                        ->orWhere(function ($q) use ($startTime, $endTime) {
                            $q->where('start_time', '<=', $startTime)
                                ->where('end_time', '>=', $endTime);
                        });
                })
                ->count();

            if ($bookedSeats >= $maxSeats) {
                return response()->json([
                    'success' => false,
                    'message' => 'Bàn không còn đủ chỗ ngồi. Vui lòng chọn lại.',
                ], 409);
            }
        }

        // Kiểm tra chế độ "room"
        if ($modeBooking == 'room') {
            $hasConflict = $this->activeBookingQuery()
                ->where('table_id', $tableId)
                ->where(function ($query) use ($startTime, $endTime) {
                    $query->whereBetween('start_time', [$startTime, $endTime])
                        ->orWhereBetween('end_time', [$startTime, $endTime])
                        ->orWhere(function ($q) use ($startTime, $endTime) {
                            $q->where('start_time', '<=', $startTime)
                                ->where('end_time', '>=', $endTime);
                        });
                })
                ->exists();

            if ($hasConflict) {
                return response()->json([
                    'success' => false,
                    'message' => 'Phòng này đã được đặt trong thời gian bạn chọn. Vui lòng chọn lại.',
                ], 409);
            }
            if ($table->code == 'C1') {
                $tableIds = Table::whereIn('code', ['C1', 'C2', 'C3'])->pluck('id')->toArray();
                $hasSeatBooking = $this->activeBookingQuery()
                    ->whereIn('table_id', $tableIds)
                    ->where('mode_booking', 'seat')
                    ->where(function ($query) use ($startTime, $endTime) {
                        $query->whereBetween('start_time', [$startTime, $endTime])
                            ->orWhereBetween('end_time', [$startTime, $endTime])
                            ->orWhere(function ($q) use ($startTime, $endTime) {
                                $q->where('start_time', '<=', $startTime)
                                    ->where('end_time', '>=', $endTime);
                            });
                    })
                    ->exists();

                if ($hasSeatBooking) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Phòng đã được đặt trong thời gian này. Vui lòng chọn lại.',
                    ], 409);
                }
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Đặt bàn thành công.',
        ]);
    }

    public function getVietQR(Booking $booking)
    {
        $bankCode = config('bank.bank_code');
        $accountNumber = config('bank.bank_account_number');
        $amount = $booking->total_price;
        $paymentNote = "Đặt bàn - {$booking->package->name}";

        $qrCodeUrl = "https://img.vietqr.io/image/{$bankCode}-{$accountNumber}-compact2.png?amount={$amount}&addInfo=" . urlencode($paymentNote);

        return response()->json([
            'qrCodeUrl' => $qrCodeUrl,
        ]);
    }

    public function uploadProof(Request $request)
    {
        $request->validate([
            'booking_id' => 'required|exists:bookings,id',
            'proof' => 'required|image|max:5120', // 5MB
        ]);

        $path = $request->file('proof')->store('proofs', 'public');

        $booking = Booking::find($request->booking_id);
        $booking->proof_image = $path;
        $booking->status = 'confirmed';
        if ($booking->table) {
            $booking->table->update(['status' => 'occupied']);
        }
        $booking->save();
        if ($booking->table && $booking->table->code == 'C1') {
            $listTableOccupied = Table::whereIn('code', ['C2', 'C3'])->get();
            foreach ($listTableOccupied as $table) {
                $table->status = 'occupied';
                $table->save();
            }
        }
        $booking->load('package', 'table', 'extras');
        $user = User::where('role', 'admin')->first();
                    $user->notify(new BookingCreated($booking));
        broadcast(new NewBookingCreated($booking))->toOthers();

        return response()->json([
            'message' => 'Ảnh xác nhận đã được lưu',
            'path' => $path
        ]);
    }

    public function findUserByCard(Request $request)
    {
        $request->validate([
            'cardParam' => 'required|string|max:15',
        ]);

        // $user = User::where('phone', $request->phoneParam)->first();
        $card = VipCard::where('card_number', $request->cardParam)->first();
        if (!$card) {
            return response()->json(['message' => 'Không tìm thấy thẻ VIP'], 404);
        }
        $user = User::find($card->user_id);

        return response()->json(['user' => $user, 'card' => $card]);
    }

    public function findUserByPhone(Request $request)
    {
        $request->validate([
            'phoneParam' => 'required|string|max:15',
        ]);

        $user = User::where('phone', $request->phoneParam)->first();
        if (!$user) {
            return response()->json(['message' => 'Không tìm thấy người dùng'], 404);
        }

        return response()->json(['user' => $user]);
    }

    public function getListBookings(Request $request)
    {
        $now = Carbon::now();

        // Staff thấy các đơn đã sẵn sàng hoặc đang chờ thu/xác nhận thanh toán.
        $todayBookings = Booking::with('package', 'table', 'extras')
            ->where(function($q) {
                $q->where('status', 'confirmed')
                  ->orWhere(function($q2) {
                      $q2->where('status', 'pending')
                         ->whereIn('payment_method', ['cash', 'transfer']);
                  });
            })
            ->where('is_served', false)
            ->whereDate('start_time', $now->toDateString())
            ->get();
        $future = $todayBookings->filter(fn($b) => Carbon::parse($b->start_time)->gte($now))
            ->sortBy('start_time')
            ->values();
        $past = $todayBookings->filter(fn($b) => Carbon::parse($b->start_time)->lt($now))
            ->sortBy('start_time')
            ->values();
        $sorted = $future->merge($past);

        return response()->json(['bookings' => $sorted]);
    }

    public function getAllBookings(Request $request)
    {
        $month = $request->query('month', now()->month);
        $year = $request->query('year', now()->year);
        $search = $request->query('search', '');

        $query = Booking::with('package', 'table', 'extras')
            ->whereMonth('start_time', $month)
            ->whereYear('start_time', $year);

        if (!empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('full_name', 'like', '%' . $search . '%')
                  ->orWhere('phone', 'like', '%' . $search . '%');
                  
                // Hỗ trợ tìm kiếm theo ID đơn hàng (#ORD-123 hoặc 123)
                $numericSearch = preg_replace('/[^0-9]/', '', $search);
                if (!empty($numericSearch)) {
                    $q->orWhere('id', $numericSearch);
                }
            });
        }

        $bookings = $query->orderByDesc('created_at')->get();

        return response()->json(['bookings' => $bookings]);
    }

    public function addMember(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'required|string|max:15',
            'image' => 'nullable|image|max:2048',
            'role' => 'required|string',
            'note' => 'nullable|string',
        ]);
        $user = User::create([
            'name' => $request->name,
            'phone' => $request->phone,
            'role' => $request->role,
            'note' => $request->note,
        ]);
        if ($request->hasFile('image')) {
            $path = $request->file('image')->store('users', 'public');
            $user->image = $path;
            $user->save();
        }

        return response()->json([
            'message' => 'Thêm thành viên thành công',
            'user' => $user,
        ]);
    }

    public function markAsServed(Request $request, StockDeductionService $stockDeductionService)
    {
        $request->validate([
            'booking_id' => 'required|exists:bookings,id',
        ]);

        $booking = Booking::with('extras')->find($request->booking_id);
        if (!$booking) {
            return response()->json(['message' => 'Không tìm thấy đặt bàn'], 404);
        }

        if ($booking->is_served) {
            return response()->json(['message' => 'Đơn này đã được xác nhận phục vụ', 'booking' => $booking]);
        }

        $deductItems = $this->bookingDeductItems($booking);

        DB::transaction(function () use ($booking, $deductItems, $request, $stockDeductionService) {
            if (!empty($deductItems)) {
                $stockDeductionService->deductByOrder(
                    'booking_' . $booking->id,
                    $deductItems,
                    $request->user()?->id,
                    'Trừ NVL khi nhân viên xác nhận đơn #' . $booking->id
                );
            }

            $booking->is_served = true;
            // Nếu là đơn tiền mặt đang chờ thanh toán, chuyển thành confirmed (Hoàn thành)
            if ($booking->payment_method === 'cash' && $booking->status === 'pending') {
                $booking->status = 'confirmed';
            }
            $booking->save();
        });

        return response()->json(['message' => 'Đánh dấu là đã phục vụ', 'booking' => $booking]);
    }

    public function checkBookingStock(Booking $booking, StockDeductionService $stockDeductionService)
    {
        $booking->load('extras');

        return response()->json([
            'stock_check' => $stockDeductionService->checkAvailability($this->bookingDeductItems($booking)),
        ]);
    }

    public function cancelBooking(Request $request)
    {
        $validated = $request->validate([
            'booking_id' => 'required|exists:bookings,id',
            'note' => 'nullable|string|max:500',
        ]);

        $booking = Booking::with('table')->find($validated['booking_id']);
        if (!$booking) {
            return response()->json(['message' => 'Không tìm thấy đặt bàn'], 404);
        }

        if ($booking->is_served) {
            return response()->json(['message' => 'Không thể huỷ đơn đã phục vụ'], 422);
        }

        if ($booking->status === 'cancelled') {
            return response()->json(['message' => 'Đơn này đã được huỷ', 'booking' => $booking]);
        }

        DB::transaction(function () use ($booking, $validated) {
            $booking->status = 'cancelled';
            if (!empty($validated['note'])) {
                $booking->note = trim(($booking->note ? $booking->note . "\n" : '') . '[Huỷ đơn] ' . $validated['note']);
            }
            $booking->save();

            if ($booking->table) {
                $hasActiveBookings = $this->activeBookingQuery()
                    ->where('table_id', $booking->table_id)
                    ->where('id', '!=', $booking->id)
                    ->exists();

                if (!$hasActiveBookings) {
                    $booking->table->update(['status' => 'free']);
                }

                if ($booking->table->code === 'C1' && $booking->mode_booking === 'room') {
                    $tableIds = Table::whereIn('code', ['C1', 'C2', 'C3'])->pluck('id');
                    $hasClusterActiveBookings = $this->activeBookingQuery()
                        ->whereIn('table_id', $tableIds)
                        ->where('id', '!=', $booking->id)
                        ->exists();

                    if (!$hasClusterActiveBookings) {
                        Table::whereIn('id', $tableIds)->update(['status' => 'free']);
                    }
                }
            }
        });

        return response()->json(['message' => 'Đã huỷ đơn', 'booking' => $booking->fresh('table')]);
    }

    public function getListMembers()
    {
        $members = User::all()->append('image_url');

        return response()->json($members);
    }

    public function deleteMember(Request $request, $id)
    {
        $user = User::find($id);
        if (!$user) {
            return response()->json(['message' => 'Không tìm thấy thành viên'], 404);
        }

        $user->delete();

        return response()->json(['message' => 'Xóa thành viên thành công']);
    }

    public function editMember(Request $request, $id)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'required|string|max:15',
            'image' => 'nullable|image|max:2048',
            'role' => 'required|string',
            'note' => 'nullable|string',
        ]);

        $user = User::find($id);

        if (!$user) {
            return response()->json(['message' => 'Không tìm thấy thành viên'], 404);
        }
        $user->name = $request->name;
        $user->phone = $request->phone;
        $user->role = $request->role;
        $user->note = $request->note;
        if ($request->hasFile('image')) {
            $path = $request->file('image')->store('users', 'public');
            $user->image = $path;
        }

        $user->save();

        return response()->json([
            'message' => 'Cập nhật thành viên thành công',
            'user' => $user->append('image_url'),
        ]);
    }

    private function bookingDeductItems(Booking $booking): array
    {
        return $booking->extras
            ->reject(fn ($extra) => in_array(strtolower((string) $extra->category), $this->excludedStockCategories(), true))
            ->map(fn ($extra) => [
                'product_id' => $extra->id,
                'quantity' => (int) $extra->pivot->quantity,
            ])
            ->values()
            ->all();
    }

    private function excludedStockCategories(): array
    {
        return [
            'services',
            'office_services',
            'other_services',
            'others_services',
            'office services',
            'other services',
            'others services',
        ];
    }

    private function activeBookingQuery()
    {
        return Booking::query()
            ->where('is_served', false)
            ->whereIn('status', ['pending', 'confirmed']);
    }

    public function getFloorLayout(Request $request)
    {
        $floor = (int) $request->query('floor', 2);
        $layout = FloorLayout::where('floor', $floor)->first();

        // Standardized room configuration matching user floorplan image
        $standardRooms = [
            [
                'id' => 'room_d',
                'code' => 'D',
                'name' => 'Phòng D (8 chỗ)',
                'category' => 'meeting_room',
                'x' => 50,
                'y' => 40,
                'width' => 270,
                'height' => 250,
                'rotation' => 0,
                'total_seating' => 8,
                'seat_price' => 50000,
                'block_price' => 300000,
                'color' => '#1e293b',
            ],
            [
                'id' => 'room_box',
                'code' => 'BOX',
                'name' => 'Box kính (2 chỗ)',
                'category' => 'box_room',
                'x' => 140,
                'y' => 290,
                'width' => 180,
                'height' => 240,
                'rotation' => 0,
                'total_seating' => 2,
                'seat_price' => 50000,
                'block_price' => 300000,
                'color' => '#1e293b',
            ],
            [
                'id' => 'room_c',
                'code' => 'C',
                'name' => 'Phòng C (8 chỗ)',
                'category' => 'meeting_room',
                'x' => 320,
                'y' => 290,
                'width' => 270,
                'height' => 250,
                'rotation' => 0,
                'total_seating' => 8,
                'seat_price' => 50000,
                'block_price' => 300000,
                'color' => '#1e293b',
            ],
        ];

        $defaultData = [
            'floor' => $floor,
            'name' => "Tầng {$floor}",
            'gridSize' => 20,
            'canvasWidth' => 700,
            'canvasHeight' => 580,
            'rooms' => $standardRooms
        ];

        if (!$layout) {
            $layout = FloorLayout::create([
                'floor' => $floor,
                'name' => "Tầng {$floor}",
                'layout_json' => $defaultData,
            ]);

            // Ensure DB tables exist for rooms D, Box, C on first create
            foreach ($standardRooms as $room) {
                Table::updateOrCreate(
                    ['code' => $room['code']],
                    [
                        'category' => $room['category'],
                        'total_seating' => $room['total_seating'],
                        'floor' => $floor,
                        'seat_price' => $room['seat_price'],
                        'block_price' => $room['block_price'],
                        'status' => 'free',
                        'is_active' => true,
                    ]
                );
            }
        }

        return response()->json($layout);
    }

    public function saveFloorLayout(Request $request)
    {
        $validated = $request->validate([
            'floor' => 'required|integer',
            'layout_json' => 'required|array',
        ]);

        $floor = $validated['floor'];
        $layoutData = $validated['layout_json'];

        $layout = FloorLayout::updateOrCreate(
            ['floor' => $floor],
            [
                'name' => $layoutData['name'] ?? "Tầng {$floor}",
                'layout_json' => $layoutData,
            ]
        );

        if (!empty($layoutData['rooms']) && is_array($layoutData['rooms'])) {
            foreach ($layoutData['rooms'] as $room) {
                if (empty($room['code'])) continue;
                Table::updateOrCreate(
                    ['code' => $room['code']],
                    [
                        'category' => $room['category'] ?? 'meeting_room',
                        'total_seating' => (int) ($room['total_seating'] ?? 1),
                        'floor' => $floor,
                        'seat_price' => (int) ($room['seat_price'] ?? 50000),
                        'block_price' => (int) ($room['block_price'] ?? 300000),
                        'status' => 'free',
                        'is_active' => true,
                    ]
                );
            }
        }

        return response()->json([
            'message' => 'Lưu sơ đồ tầng thành công',
            'layout' => $layout,
        ]);
    }
}
