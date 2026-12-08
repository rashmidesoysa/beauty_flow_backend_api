<?php

namespace App\Http\Controllers;

use App\Exceptions\BusinessRuleException;
use App\Http\Concerns\HandlesImageUpload;
use App\Http\Requests\BrandRequest;
use App\Models\Brand;
use Illuminate\Support\Facades\DB;

class BrandController extends Controller
{
    use HandlesImageUpload;

    public function index()
    {
        $brands = Brand::with(['createdBy:id,name', 'category:id,name', 'subCategory:id,name'])->orderBy('name')->get()->map(fn ($brand) => [
            'id' => $brand->id,
            'category_id' => $brand->category_id,
            'sub_category_id' => $brand->sub_category_id,
            'name' => $brand->name,
            'description' => $brand->description,
            'image_url' => $brand->image_url,
            'created_by' => $brand->created_by,
            'created_by_name' => $brand->createdBy?->name,
            'created_at' => $brand->created_at,
            'updated_at' => $brand->updated_at,
            'category' => $brand->category ? ['id' => $brand->category->id, 'name' => $brand->category->name] : null,
            'sub_category' => $brand->subCategory ? ['id' => $brand->subCategory->id, 'name' => $brand->subCategory->name] : null,
        ]);

        return response()->json(['success' => true, 'data' => $brands]);
    }

    public function store(BrandRequest $request)
    {
        $brand = Brand::create([
            'name' => $request->name,
            'description' => $request->description,
            'image_url' => $this->resolveImage($request, 'BrandImages'),
            'category_id' => $request->category_id,
            'sub_category_id' => $request->sub_category_id,
            'created_by' => $request->user()->id,
        ]);

        return response()->json(['success' => true, 'message' => 'Brand created successfully', 'data' => $brand], 201);
    }

    public function show($id)
    {
        return response()->json(Brand::findOrFail($id));
    }

    public function update(BrandRequest $request, $id)
    {
        $brand = Brand::findOrFail($id);
        $brand->update([
            'name' => $request->name,
            'description' => $request->description,
            'image_url' => $this->resolveImage($request, 'BrandImages', $brand->image_url),
            'category_id' => $request->category_id,
            'sub_category_id' => $request->sub_category_id,
            'updated_by' => $request->user()->id,
        ]);

        return response()->json(['success' => true, 'message' => 'Brand updated successfully', 'data' => $brand]);
    }

    public function destroy($id)
    {
        $brand = Brand::withCount('items')->findOrFail($id);
        if ($brand->items_count > 0) {
            throw new BusinessRuleException('This brand still has products. Move or delete them first.', 409);
        }

        DB::transaction(function () use ($brand) {
            $brand->update(['deleted_by' => auth()->id()]);
            $brand->delete();
        });

        return response()->json(['success' => true, 'message' => 'Brand deleted successfully']);
    }
}
