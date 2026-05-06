<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Resources\OrderDetailResource;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\UserAddress;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Midtrans\Config;

class DashboardController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $user_id = Auth::user()->id;
        $orders = Order::with('items', 'items.product')->where('user_id', $user_id)->latest()->paginate(10);

        return Inertia::render('User/Dashboard', [
            'orders' => $orders
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $user = $request->user();
        
        // Fetch order from DB instead of request object
        $order = Order::with('items', 'items.product')->where('id', $request->order_id)
            ->where('user_id', $user->id)
            ->where('status', 'pending')
            ->firstOrFail();

        $userAddress = UserAddress::where('user_id', $user->id)->where('isMain', 1)->first();
        // Set your Merchant Server Key
        Config::$serverKey = config('midtrans.server_key');
        // Set to Development/Sandbox Environment (default). Set to true for Production Environment (accept real transaction).
        Config::$isProduction = config('midtrans.is_production', false);
        // Set sanitization on (default)
        Config::$isSanitized = true;
        // Set 3DS transaction for credit card to true
        Config::$is3ds = true;

        $total_price = $order->gross_amount + $order->courir_price;

        $params = array(
            'transaction_details' => array(
                'order_id' => $order->order_id,
                'gross_amount' => intval($total_price), // Need to send total price including shipping
            ),
            'customer_details' => array(
                'first_name' => 'Mr',
                'last_name' => $user->name,
                'email' => $user->email,
                'phone' => $userAddress ? $userAddress->no_hp : '',
            ),
        );

        $total_product = 0;
        foreach ($order->items as $item){
            $total_product += $item->quantity;
        }

        try {
            $snapToken = \Midtrans\Snap::getSnapToken($params);
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('Midtrans Snap API Error: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Payment service is currently unavailable. Please try again later.');
        }

        return Inertia::render('User/Payment',[
            'order' => $order,
            'total_product' => $total_product,
            'total_price' => $total_price,
            'token' => $snapToken,
        ]);
    }

    public function response(Request $request){
        \Illuminate\Support\Facades\Log::channel('payment')->info('Midtrans callback received', $request->all());

        $server_key = config('midtrans.server_key');
        $hashed = hash('sha512', $request->order_id.$request->status_code.$request->gross_amount.$server_key);
        
        if($hashed !== $request->signature_key){
            \Illuminate\Support\Facades\Log::channel('payment')->warning('Invalid signature key', ['request' => $request->all()]);
            return response()->json(['status' => 'error', 'message' => 'Invalid signature'], 403);
        }

        $order = Order::with('items')->where('order_id',$request->order_id)->first();

        if (!$order) {
            return response()->json(['status' => 'error', 'message' => 'Order not found'], 404);
        }

        if ($order->status === 'paid') {
            return response()->json(['status' => 'success', 'message' => 'Order already paid']);
        }

        $status = $request->transaction_status;

        try {
            if (in_array($status, ['settlement', 'capture'])) {
                \Illuminate\Support\Facades\DB::transaction(function() use ($order, $request) {
                    foreach ($order->items as $item){
                        $product = Product::lockForUpdate()->find($item->product_id);
                        if ($product) {
                            $product->quantity -= $item->quantity;
                            if($product->quantity <= 0){
                                $product->quantity = 0;
                                $product->inStock = 0;
                            }
                            $product->save();
                        }
                    }
                    $order->status = 'paid';
                    $order->paid_at = $request->transaction_time;
                    $order->save();

                    $payment = Payment::where('order_id', $order->id)->first();
                    if ($payment) {
                        $payment->status = 'Success';
                        $payment->midtrans_transaction_id = $request->transaction_id;
                        $payment->midtrans_payment_type = $request->payment_type;
                        $payment->paid_at = $request->transaction_time;
                        $payment->save();
                    }
                });
                \Illuminate\Support\Facades\Log::channel('payment')->info('Order updated to paid', ['order_id' => $order->order_id]);
            } elseif (in_array($status, ['cancel', 'deny', 'expire'])) {
                $order->status = 'failed';
                $order->save();
                \Illuminate\Support\Facades\Log::channel('payment')->info('Order updated to failed', ['order_id' => $order->order_id]);
            }
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::channel('payment')->error('Failed to update order', [
                'order_id' => $order->order_id,
                'error' => $e->getMessage()
            ]);
            return response()->json(['status' => 'error'], 500);
        }

        return response()->json(['status' => 'success']);
    }

    /**
     * Display the specified resource.
     */
    public function invoice($id)
    {
        $order = Order::with('items', 'items.product')->where('id',$id)->first();
        $user = UserAddress::with('user')->where('id', $order->user_address_id)->first();

        $data = [];
        foreach ($order->items as $item){
                foreach ($item->product as $prod){
                    $data[] = [
                        'order_id' => $order->order_id,
                        'title' => $prod->title,
                        'gross_amount' => intval($order->gross_amount),
                        'quantity' => $item->quantity,
                        'unit_price' => $item->unit_price,
                        'status' => $order->status,
                        'paid_at' => $order->paid_at,
                        'courir' => $order->courir,
                        'courir_type' => $order->courir_type,
                        'courir_price' => $order->courir_price,
                    ];
                }
         }
        $sub_total = intval($order->gross_amount);
        $total_price = $order->gross_amount + $order->courir_price;

        return Inertia::render('User/Invoice',[
            'order' => $order,
            'sub_total' => $sub_total,
            'total_price' => $total_price,
            'data' => $data,
            'user' => $user
        ]);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }
}
