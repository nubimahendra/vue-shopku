<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\UserAddress;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Inertia\Inertia;

class AddressController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $id = $request->user()->id;
        $address  = UserAddress::with('user')
            ->when($request->search, function ($query, $search) {
                $query->where('type', 'like', '%' . $search . '%')
                    ->OrWhere('province', 'like', '%' . $search . '%')
                    ->OrWhere('address1', 'like', '%' . $search . '%')
                    ->OrWhere('no_hp', 'like', '%' . $search . '%')
                    ->OrWhere('city', 'like', '%' . $search . '%');
            })
            ->where('user_id', $id)
            ->paginate(10)->withQueryString();

        $con =  Http::withHeaders([
            'key' => '067f3c3070f9ba9652054f7f1eb0e182',
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ])->get('https://api.rajaongkir.com/starter/province');
        $provinces = $con['rajaongkir']['results'];



        return Inertia::render('User/UserAddress/Index',[
            'address' => $address,
            'provinces' => $provinces,
        ]);
    }

    public function getCity($id)
    {
        $response = Http::withHeaders([
            'key' => '067f3c3070f9ba9652054f7f1eb0e182',
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ])->get('https://api.rajaongkir.com/starter/city?province=' . $id);

        $dataCities = $response['rajaongkir']['results'];

        return response()->json(['data' => $dataCities]);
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
        $request->validate([
            'type' => 'required|string|in:home,office,school',
            'address1' => 'required|string|max:255',
            'no_hp' => 'required|string|max:15',
            'postcode' => 'required|string|max:10',
            'country_code' => 'required|string|max:5',
            'prov_id' => 'required|integer',
            'city_id' => 'required|integer',
            'isMain' => 'boolean'
        ]);

        $address = new UserAddress;
        $address->type = $request->type;
        $address->address1 = $request->address1;
        $address->no_hp = $request->no_hp;
        $address->isMain = $request->isMain ?? 0;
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

            $data = $response['rajaongkir']['results'];

            $address->province = $data['province'];
            $address->city = $data['city_name'];
        } catch (\Exception $e) {
            return redirect()->back()->with('errors', 'Failed to fetch city details from RajaOngkir');
        }

        if ($address->save()){
            return redirect()->route('address')->with('success', 'Address created successfully.');
        }else{
            return redirect()->back()->with('errors', 'Failed create address');
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        //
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
    public function update(Request $request, $id)
    {
        $request->validate([
            'type' => 'required|string|in:home,office,school',
            'address1' => 'required|string|max:255',
            'no_hp' => 'required|string|max:15',
            'postcode' => 'required|string|max:10',
            'country_code' => 'required|string|max:5',
            'prov_id' => 'required|integer',
            'city_id' => 'required|integer',
            'isMain' => 'boolean'
        ]);

        $address = UserAddress::findOrFail($id);
        
        // Ensure user owns this address
        if ($address->user_id !== $request->user()->id) {
            abort(403);
        }

        $address->type = $request->type;
        $address->address1 = $request->address1;
        $address->no_hp = $request->no_hp;
        $address->isMain = $request->isMain ?? 0;
        $address->postcode = $request->postcode;
        $address->country_code = $request->country_code;
        $address->city_id = $request->city_id;
        $address->prov_id = $request->prov_id;

        try {
            $response = Http::withHeaders([
                'key' => config('services.rajaongkir.key'),
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ])->get(config('services.rajaongkir.base_url') . '/city?id='.$request->city_id.'&province='.$request->prov_id);

            $data = $response['rajaongkir']['results'];

            $address->province = $data['province'];
            $address->city = $data['city_name'];
        } catch (\Exception $e) {
            return redirect()->back()->with('errors', 'Failed to fetch city details from RajaOngkir');
        }

        if ($address->save()){
            return redirect()->route('address')->with('success', 'Address updated successfully.');
        }else{
            return redirect()->back()->with('errors', 'Failed update address');
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy($id)
    {
        $address = UserAddress::findOrFail($id);
        if($address){
            $address->delete();
        }
        return redirect()->route('address')->with('success', 'Address deleted successfully.');
    }
}
