<?php

namespace App\Http\Controllers\User;

use App\Helper\CartHelper;
use App\Http\Controllers\Controller;
use App\Http\Resources\CartResource;
use App\Http\Resources\ProductResource;
use App\Models\Cart;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\UserAddress;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Inertia\Inertia;

class CartController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        //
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
    public function store(Request $request, Product $product)
    {
        $quantity = $request->post('quantity', 1);
        $user = $request->user();

        if ($product->quantity < $quantity || !$product->inStock) {
            return redirect()->back()->with('errors', 'Product out of stock or insufficient quantity');
        }

        if($user){
            $cartItem = Cart::where(['user_id' => $user->id, 'product_id' => $product->id])->first();

            if($cartItem){
                $cartItem->quantity += 1;
                $cartItem->save();
            }else{
                Cart::create([
                    'user_id' => $user->id,
                    'product_id' => $product->id,
                    'quantity' => 1
                ]);
            }
            Cache::forget('carts_global_count');
        }else{
            $cartItems = CartHelper::getCookieCartItems();
            $isProductExist = false;
            foreach ($cartItems as $item){
                if($item['product_id'] == $product->id){
                    $item['quantity'] += $quantity;
                    $isProductExist = true;
                    break;
                }
            }
            if (!$isProductExist) {
                $cartItems[] = [
                    'user_id' => null,
                    'product_id' => $product->id,
                    'quantity' => $quantity,
                    'price' => $product->price,
                ];
            }
            CartHelper::setCookieCartItems($cartItems);
        }

//        return redirect()->back()->with('success', 'cart added successfully');
    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request, Product $product)
    {
        $user = $request->user();
        try {
            $conResponse = Http::withHeaders([
                'key' => config('services.rajaongkir.key'),
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ])->get(config('services.rajaongkir.base_url') . '/province');

            if ($conResponse->failed()) {
                throw new \Exception('Failed to fetch provinces from RajaOngkir');
            }
            $provinces = $conResponse['rajaongkir']['results'] ?? [];
        } catch (\Exception $e) {
            $provinces = [];
            \Illuminate\Support\Facades\Log::error('RajaOngkir Province API Error: ' . $e->getMessage());
        }

        if($user){
            $carts = Cart::with('product', 'product_image')->where('user_id', $user->id)->get();
            $userAddress = UserAddress::where('user_id', $user->id)->where('isMain', 1)->first();
            $shippingCosts = [];
            if($userAddress){
                // Re-calculate actual total weight based on cart items
                $totalWeight = 0;
                foreach ($carts as $cartItem) {
                    $totalWeight += ($cartItem->product->weight > 0 ? $cartItem->product->weight : 1000) * $cartItem->quantity;
                }

                try {
                    $response = Http::withHeaders([
                        'key' => config('services.rajaongkir.key'),
                    ])->post(config('services.rajaongkir.base_url') . '/cost', [
                        'origin' => config('services.rajaongkir.origin_city', 501), //yogyakarta
                        'originType' => 'city',
                        'destination' => $userAddress->prov_id,
                        'destinationType' => 'city',
                        'weight' => max($totalWeight, 1),
                        'courier' => 'jne',
                    ]);

                    if ($response->failed()) {
                        throw new \Exception('Failed to fetch cost from RajaOngkir');
                    }

                    $costs = $response['rajaongkir']['results'] ?? [];
                    foreach ($costs as $cost) {
                        foreach ($cost['costs'] as $val) {
                            $price = $val['cost'][0]['value'];
                            $shippingCosts[] = [
                                'name' => $cost['code'],
                                'type' => $val['service'],
                                'price' => $price,
                            ];
                        }
                    }
                } catch (\Exception $e) {
                    \Illuminate\Support\Facades\Log::error('RajaOngkir Cost API Error: ' . $e->getMessage());
                }
            }

            $count = Cart::where('user_id', $user->id)->count();
            $total = 0;

            if ($carts->count() != 0){
                foreach ($carts as $cart){
                    $item = Product::find($cart->product_id);
                    $sum = $item->price * $cart->quantity;
                    $total += $sum;
                }
                if($cart->count() > 0) {
                    return Inertia::render('User/CartList', [
                        'carts' => $carts,
                        'count' => $count,
                        'total' => $total,
                        'provinces' => $provinces,
                        'userAddress' => $userAddress,
                        'shippings' => $shippingCosts
                    ]);
                }else {
                    return redirect()->back()->with('errors', 'You dont have product in cart');
                }
            }else{
                return Inertia::render('User/CartList', [
                    'userAddress' => $userAddress,
                    'provinces' => $provinces,
                ]);
            }
        }else{
            $cart = CartHelper::getCookieCartItems();
            if(count($cart) > 0){
                $cart = new CartResource(CartHelper::getProductsAndCartItems());
                return Inertia::render('User/CartList',[
                    'cart' => $cart,
                ]);
            }else{
                return redirect()->back()->with('errors', 'You dont have product in cart');
            }
        }

    }

    public function addAddress(Request $request)
    {

        $address = new UserAddress;
        $address->type = $request->type;
        $address->address1 = $request->address1;
        $address->no_hp = $request->no_hp;
        $address->isMain = $request->isMain;
        $address->postcode = $request->postcode;
        $address->country_code = $request->country_code;
        $address->city_id = $request->city_id;
        $address->prov_id = $request->prov_id;
        $address->user_id = $request->user()->id;

        try {
            $response = Http::withHeaders([
                'key' => config('services.rajaongkir.key'),
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ])->get(config('services.rajaongkir.base_url') . '/city?id='.$request->city_id.'&province='.$request->prov_id);

            if ($response->failed()) {
                throw new \Exception('Failed to fetch city from RajaOngkir');
            }

            $data = $response['rajaongkir']['results'] ?? [];

            $address->province = $data['province'] ?? '';
            $address->city = $data['city_name'] ?? '';
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('RajaOngkir City API Error: ' . $e->getMessage());
            return redirect()->back()->with('errors', 'Failed to fetch city details. Please try again.');
        }

        if ($address->save()){
            return redirect()->route('cart.show')->with('success', 'Address created successfully.');
        }else{
            return redirect()->back()->with('errors', 'Failed create address');
        }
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
    public function update(Request $request, Product $product)
    {
        $quantity = $request->integer('quantity');
        $user = $request->user();

        if($user){
            Cart::query()->where(['user_id' => $user->id, 'product_id' => $product->id])
                ->update(['quantity' => $quantity]);

        }else{
            $cartItems = CartHelper::getCookieCartItems();
            foreach ($cartItems as $item){
                if($item['product_id'] == $product->id){
                    $item['quantity'] = $quantity;
                    break;
                }
            }
        }
        Cache::forget('carts_global_count');
        return redirect()->back()->with('success', 'Success add quantity');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request, Product $product)
    {
        $user = $request->user();
        if($user){
            Cart::query()->where(['user_id' => $user->id, 'product_id' => $product->id])->first()?->delete();
            Cache::forget('carts_global_count');
            if(Cart::count() <= 0){
                return redirect()->route('home')->with('info', 'your cart is empty');
            }else{
                return redirect()->back()->with('success', 'item removed succesfully');
            }
        }else{
            $cartItems = Cart::getCookieCartItems();
            foreach ($cartItems as $i => &$item) {
                if ($item['product_id'] === $product->id) {
                    array_splice($cartItems, $i, 1);
                    break;
                }
            }
            CartHelper::setCookieCartItems($cartItems);
            if (count($cartItems) <= 0) {
                return redirect()->route('home')->with('info', 'your cart is empty');
            } else {
                return redirect()->back()->with('success', 'item removed successfully');
            }
        }
    }
}
